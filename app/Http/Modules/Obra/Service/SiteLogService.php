<?php

namespace App\Http\Modules\Obra\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\SiteLog;
use App\Http\Modules\Obra\Models\SiteLogAttachment;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Bitácora de obra: registro diario por centro de costos, adjuntos en el S3 y datos para el PDF.
 */
class SiteLogService
{
    protected function disk(): Filesystem
    {
        return Storage::disk(config('bitacora_obra.disk'));
    }

    public function list(Tower $tower, ?string $from, ?string $to, int $perPage = 15): array
    {
        $page = $this->query($tower, $from, $to)->orderByDesc('date')->paginate($perPage);

        return [
            'data' => collect($page->items())->map(fn (SiteLog $log) => $this->present($log))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ];
    }

    /** Novedades recientes del centro de costos (sección «Últimas novedades» del tablero). */
    public function news(Tower $tower, int $limit = 10): Collection
    {
        return SiteLog::where('tower_id', $tower->id)->whereNotNull('news')->with('user:id,name')
            ->orderByDesc('date')->limit($limit)->get()
            ->map(fn (SiteLog $l) => ['id' => $l->id, 'date' => $l->date->toDateString(), 'news' => $l->news, 'user' => $l->user?->name]);
    }

    public function save(Tower $tower, array $data, User $user, ?SiteLog $log = null): SiteLog
    {
        $taken = SiteLog::where('tower_id', $tower->id)->whereDate('date', $data['date'])
            ->when($log, fn ($q) => $q->whereKeyNot($log->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['date' => 'Ya hay un registro de bitácora para ese día. Edítalo desde el listado.']);
        }

        $data['personnel'] = collect($data['personnel'] ?? [])
            ->map(fn (array $p) => ['role' => trim($p['role']), 'count' => (int) $p['count']])->values()->all();
        $data['personnel_total'] = array_sum(array_column($data['personnel'], 'count'));

        if ($log) {
            $log->update($data);
        } else {
            $log = SiteLog::create([...$data, 'tower_id' => $tower->id, 'user_id' => $user->id]);
        }

        return $log->fresh();
    }

    public function delete(SiteLog $log): void
    {
        $paths = $log->attachments()->pluck('file_path');
        DB::transaction(fn () => $log->delete());
        $paths->each(fn (string $path) => $this->removeFile($path));
    }

    public function attach(SiteLog $log, UploadedFile $file, User $user): SiteLogAttachment
    {
        $log->loadMissing('tower.project');
        $clean = fn (?string $text) => trim(preg_replace('/[^A-Za-z0-9 ._-]+/', ' ', Str::ascii((string) $text)), ' .');
        $folder = implode('/', [
            trim(config('bitacora_obra.folder'), '/'),
            $clean($log->tower->project?->name) ?: 'PROYECTO',
            $clean($log->tower->name) ?: "TORRE {$log->tower_id}",
            $log->date->toDateString(),
        ]);
        $extension = strtolower($file->getClientOriginalExtension());
        $base = Str::limit($clean(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'archivo', 100, '');
        $path = $this->disk()->putFileAs($folder, $file, $base . '-' . Str::lower(Str::random(6)) . '.' . $extension);
        if (!$path) {
            throw ValidationException::withMessages(['file' => 'No se pudo guardar el archivo. Intenta de nuevo.']);
        }

        try {
            return $log->attachments()->create([
                'file_path' => $path,
                'name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'mime' => $file->getMimeType(),
                'size' => $file->getSize(),
                'user_id' => $user->id,
            ]);
        } catch (Throwable $e) {
            $this->removeFile($path);
            throw $e;
        }
    }

    public function detach(SiteLogAttachment $attachment): void
    {
        $attachment->delete();
        $this->removeFile($attachment->file_path);
    }

    /** Si el archivo no se puede borrar del S3, el registro ya quedó bien: se deja constancia y se sigue. */
    protected function removeFile(string $path): void
    {
        try {
            $this->disk()->delete($path);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function present(SiteLog $log): array
    {
        return [
            'id' => $log->id,
            'date' => $log->date->toDateString(),
            'weather' => $log->weather,
            'weather_label' => SiteLog::WEATHER[$log->weather] ?? null,
            'personnel' => $log->personnel ?? [],
            'personnel_total' => $log->personnel_total,
            'activities' => $log->activities,
            'news' => $log->news,
            'observations' => $log->observations,
            'user' => $log->user?->name,
            'updated_at' => $log->updated_at?->toIso8601String(),
            'attachments' => $log->attachments->map(fn (SiteLogAttachment $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'size' => $a->size,
                'is_image' => $a->isImage(),
                'url' => $this->disk()->temporaryUrl($a->file_path, now()->addHours(2)),
            ])->values(),
        ];
    }

    /** Registros del rango en orden cronológico, con sus fotos reducidas e incrustadas para el PDF. */
    public function forPdf(Tower $tower, string $from, string $to): Collection
    {
        return $this->query($tower, $from, $to)->orderBy('date')->get()->map(function (SiteLog $log) {
            [$images, $files] = $log->attachments->partition(fn (SiteLogAttachment $a) => $a->isImage());
            $shown = $images->take(config('bitacora_obra.pdf_max_photos'));

            return [
                'log' => $log,
                'photos' => $shown->map(fn (SiteLogAttachment $a) => $this->thumbnail($a))->filter()->values(),
                'more_photos' => $images->count() - $shown->count(),
                'files' => $files->pluck('name')->values(),
            ];
        });
    }

    protected function thumbnail(SiteLogAttachment $attachment, int $max = 700): ?string
    {
        try {
            $image = @imagecreatefromstring((string) $this->disk()->get($attachment->file_path));
            if (!$image) {
                return null;
            }
            $scale = min(1, $max / max(imagesx($image), imagesy($image)));
            $small = imagescale($image, max(1, (int) (imagesx($image) * $scale)));
            ob_start();
            imagejpeg($small, null, 75);

            return 'data:image/jpeg;base64,' . base64_encode(ob_get_clean());
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    protected function query(Tower $tower, ?string $from, ?string $to)
    {
        return SiteLog::where('tower_id', $tower->id)
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->with(['user:id,name', 'attachments']);
    }

    public static function dateLabel(string $date): string
    {
        return Carbon::parse($date)->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    }
}
