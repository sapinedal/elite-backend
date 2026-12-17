<?php

namespace App\Http\Modules\Pilas\Service;

use App\Http\Modules\Auditoria\Service\AuditService;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Pilas\Models\PileLayout;
use App\Http\Modules\Pilas\Models\PileMaterial;
use App\Http\Modules\Pilas\Models\PileProgressLog;
use App\Http\Modules\Pilas\Models\PilePour;
use App\Http\Modules\Pilas\Models\PileStratum;
use App\Http\Modules\Pilas\Templates\SanMiguelTorre3;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Seguimiento de pilas: planta, perfil geotécnico, avance diario de excavación y vaciado,
 * con los mismos cálculos de la herramienta de obra (avance, rendimiento y fecha estimada).
 */
class PileService
{
    /** Plantillas de geometría que se pueden cargar a una torre sin pilas. */
    public const TEMPLATES = [
        SanMiguelTorre3::KEY => SanMiguelTorre3::class,
    ];

    // ---------------------------------------------------------------- Acceso

    public function assertTowerAccess(User $user, Tower $tower): void
    {
        if (!$user->canAccessProject((int) $tower->project_id)) {
            throw new HttpException(403, 'No tienes acceso al proyecto de esta torre.');
        }
    }

    /** Torres (centros de costos) del proyecto activo o de los proyectos accesibles del usuario. */
    public function towersFor(User $user, ?int $activeProjectId): Collection
    {
        $query = Tower::query()->with('project:id,name,code')->withCount('piles as piles_count')->orderBy('project_id')->orderBy('name');

        if ($activeProjectId) {
            $query->where('project_id', $activeProjectId);
        } elseif (($ids = $user->accessibleProjectIds()) !== null) {
            $query->whereIn('project_id', $ids);
        }

        return $query->get(['id', 'project_id', 'name', 'code', 'is_indirect'])->map(fn (Tower $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'code' => $t->code,
            'project' => $t->project?->only(['id', 'name', 'code']),
            'piles_count' => (int) $t->piles_count,
        ]);
    }

    // ---------------------------------------------------------------- Lectura

    public function towerDashboard(Tower $tower): array
    {
        $layout = PileLayout::where('tower_id', $tower->id)->first();
        $today = Carbon::today()->toDateString();

        // Indicadores de las jornadas calculados en la base de datos: no se traen todos los registros
        // de excavación, solo un resumen por pila (la consulta se repite cada vez que la vista se refresca).
        $logs = fn () => PileProgressLog::query()->whereColumn('pile_progress_logs.pile_id', 'piles.id');
        $piles = Pile::where('tower_id', $tower->id)
            ->select('piles.*')
            ->selectSub($logs()->selectRaw('count(distinct date)'), 'agg_working_days')
            ->selectSub($logs()->selectRaw('coalesce(sum(advance), 0)')->whereDate('date', $today), 'agg_today_advance')
            ->selectSub($logs()->selectRaw('max(date)'), 'agg_last_date')
            ->with('pour:id,pile_id,date,actual_volume')
            ->orderBy('code')
            ->get();

        $rows = $piles->map(fn (Pile $p) => $this->pileSummary($p));

        $targetMeters = $piles->sum('target_depth');
        $dugMeters = $piles->sum('current_depth');
        $todayMeters = $rows->sum('today_advance');
        $byStatus = collect(array_keys(Pile::STATUSES))->mapWithKeys(fn ($s) => [$s => $piles->where('status', $s)->count()]);

        return [
            'tower' => [
                'id' => $tower->id,
                'name' => $tower->name,
                'code' => $tower->code,
                'project' => $tower->project?->only(['id', 'name', 'code']),
            ],
            'layout' => $layout ? [
                'axes_x' => $layout->axes_x ?? [],
                'axes_y' => $layout->axes_y ?? [],
                'default_target_depth' => $layout->default_target_depth,
                'default_bell_start_depth' => $layout->default_bell_start_depth,
                'template' => $layout->template,
            ] : null,
            'strata' => PileStratum::where('tower_id', $tower->id)->orderBy('sort')->orderBy('depth_start')->get(),
            'piles' => $rows->values(),
            'kpis' => [
                'total' => $piles->count(),
                'target_meters' => round($targetMeters, 2),
                'dug_meters' => round($dugMeters, 2),
                'progress_pct' => $targetMeters > 0 ? round($dugMeters / $targetMeters * 100, 1) : 0,
                'today_meters' => round($todayMeters, 2),
                'by_status' => $byStatus,
                'active' => ($byStatus[Pile::STATUS_DIGGING] ?? 0) + ($byStatus[Pile::STATUS_CAMPANA] ?? 0),
                // Excavación terminada (lista para acero o vaciado), con acero y vaciadas: llegaron a la cota
                'excavated' => ($byStatus[Pile::STATUS_DONE] ?? 0) + ($byStatus[Pile::STATUS_STEEL] ?? 0) + ($byStatus[Pile::STATUS_POURED] ?? 0),
                'poured_volume' => round($piles->pluck('pour')->filter()->sum('actual_volume'), 2),
            ],
            'templates' => collect(self::TEMPLATES)->map(fn ($class, $key) => ['key' => $key, 'label' => $class::LABEL])->values(),
            'statuses' => Pile::STATUSES,
            'version' => $this->towerVersion($tower),
        ];
    }

    /**
     * Huella de los datos de la torre. La vista la consulta cada pocos segundos y solo vuelve a
     * pedir el tablero completo cuando cambia (alguien registró, corrigió o parametrizó algo).
     */
    public function towerVersion(Tower $tower): string
    {
        $stamp = fn ($query, string $table) => $query->selectRaw("count(*) as c, max({$table}.updated_at) as u")->first()?->only(['c', 'u']);
        $pileIds = Pile::select('id')->where('tower_id', $tower->id);

        return md5(json_encode([
            $stamp(Pile::query()->where('tower_id', $tower->id), 'piles'),
            $stamp(PileProgressLog::query()->whereIn('pile_id', $pileIds), 'pile_progress_logs'),
            $stamp(PilePour::query()->whereIn('pile_id', $pileIds), 'pile_pours'),
            $stamp(PileStratum::query()->where('tower_id', $tower->id), 'pile_strata'),
            $stamp(PileLayout::query()->where('tower_id', $tower->id), 'pile_layouts'),
        ]));
    }

    public function pileDetail(Pile $pile): array
    {
        $pile->load(['logs.user:id,name', 'logs.material:id,name,color,pattern', 'pour.user:id,name']);

        return [
            ...$this->pileSummary($pile),
            'logs' => $pile->logs->map(fn (PileProgressLog $l) => [
                'id' => $l->id,
                'date' => $l->date->toDateString(),
                'depth_start' => $l->depth_start,
                'depth_end' => $l->depth_end,
                'advance' => $l->advance,
                'notes' => $l->notes,
                'material' => $l->material?->only(['id', 'name', 'color', 'pattern']),
                'stone_removal' => $l->stone_removal,
                'mining_inches' => $l->mining_inches,
                'mochos' => (bool) $l->mochos,
                'support_url' => $l->supportUrl(),
                'support_name' => $l->support_name,
                'photo_url' => $l->photoUrl(),
                'photo_name' => $l->photo_name,
                'user' => $l->user?->name,
                'created_at' => $l->created_at,
            ])->values(),
            'pour' => $pile->pour ? [
                ...$pile->pour->only(['id', 'theoretical_volume', 'actual_volume', 'fc', 'slump', 'remision', 'supplier', 'notes']),
                'date' => $pile->pour->date->toDateString(),
                'user' => $pile->pour->user?->name,
            ] : null,
        ];
    }

    /** Datos de la pila con sus indicadores calculados. */
    public function pileSummary(Pile $pile): array
    {
        $pour = $pile->relationLoaded('pour') ? $pile->pour : $pile->pour()->first();

        if (array_key_exists('agg_working_days', $pile->getAttributes())) {
            // Resumen calculado en la consulta del tablero
            $workingDays = (int) $pile->getAttribute('agg_working_days');
            $todayAdvance = (float) $pile->getAttribute('agg_today_advance');
            $lastDate = $pile->getAttribute('agg_last_date') ? substr((string) $pile->getAttribute('agg_last_date'), 0, 10) : null;
        } else {
            $logs = $pile->relationLoaded('logs') ? $pile->logs : $pile->logs()->get();
            $workingDays = $logs->map(fn ($l) => $l->date->toDateString())->unique()->count();
            $todayAdvance = (float) $logs->filter(fn ($l) => $l->date->isToday())->sum('advance');
            $lastDate = $logs->last()?->date->toDateString();
        }

        $depth = (float) $pile->current_depth;
        $target = (float) $pile->target_depth;
        $avg = $workingDays > 0 ? $depth / $workingDays : 0;
        $remaining = max(0, $target - $depth);
        $etaDays = null;
        $etaDate = null;

        if (!in_array($pile->status, [Pile::STATUS_DONE, Pile::STATUS_STEEL, Pile::STATUS_POURED], true) && $avg > 0) {
            $etaDays = (int) ceil($remaining / $avg);
            $etaDate = Carbon::today()->addDays($etaDays)->toDateString();
        }

        return [
            'id' => $pile->id,
            'code' => $pile->code,
            'number' => $pile->number,
            'label' => $pile->label(),
            'name' => $pile->name ?: "Pila {$pile->code}",
            'axis_x' => $pile->axis_x,
            'axis_y' => $pile->axis_y,
            'type' => $pile->type,
            'shaft_d' => $pile->shaft_d,
            'bell_d' => $pile->bell_d,
            'casing_d' => $pile->casing_d,
            'x' => $pile->x,
            'y' => $pile->y,
            'target_depth' => $target,
            'bell_start_depth' => (float) $pile->bell_start_depth,
            'current_depth' => round($depth, 2),
            'remaining_depth' => $pile->status === Pile::STATUS_POURED ? 0 : round($remaining, 2),
            'progress_pct' => $pile->status === Pile::STATUS_POURED ? 100 : ($target > 0 ? round(min(100, $depth / $target * 100), 1) : 0),
            'status' => $pile->status,
            'status_label' => Pile::STATUSES[$pile->status] ?? $pile->status,
            'started_at' => $pile->started_at?->toDateString(),
            'steel_installed_at' => $pile->steel_installed_at?->toDateString(),
            'steel_notes' => $pile->steel_notes,
            'last_date' => $lastDate,
            'working_days' => $workingDays,
            'avg_m_per_day' => round($avg, 2),
            'eta_days' => $etaDays,
            'eta_date' => $etaDate,
            'theoretical_volume' => $pile->theoreticalVolume(),
            'poured_at' => $pour?->date->toDateString(),
            'today_advance' => round($todayAdvance, 2),
        ];
    }

    // ---------------------------------------------------------------- Avance de excavación

    /**
     * Registra la cota alcanzada en una jornada. Se puede ingresar la cota final o los metros excavados.
     */
    public function addProgress(Pile $pile, array $data, User $user): PileProgressLog
    {
        $this->assertNotPoured($pile);

        return DB::transaction(function () use ($pile, $data, $user) {
            $pile = Pile::lockForUpdate()->findOrFail($pile->id);
            $last = $pile->logs()->get()->last();
            $current = (float) $pile->current_depth;

            if ($last && $data['date'] < $last->date->toDateString()) {
                throw ValidationException::withMessages([
                    'date' => "La fecha no puede ser anterior al último registro ({$last->date->toDateString()}). Para corregir un día anterior, edítalo en el historial.",
                ]);
            }

            $depthEnd = match ($data['mode']) {
                'none' => $current, // jornada sin metros excavados
                'delta' => $current + (float) $data['value'],
                default => (float) $data['value'],
            };
            if ($data['mode'] !== 'none') {
                $this->assertDepth($pile, $depthEnd, $current);
            }

            $log = $pile->logs()->create([
                'date' => $data['date'],
                'depth_start' => $current,
                'depth_end' => round($depthEnd, 2),
                'advance' => round($depthEnd - $current, 2),
                'notes' => $data['notes'] ?? null,
                'user_id' => $user->id,
                ...$this->fieldValues($data),
            ]);
            $this->syncSupport($log, $data);
            $this->syncPhoto($log, $data);
            $log->save();

            $this->recompute($pile);
            $this->audit('progress_added', $data['mode'] === 'none'
                ? "Registró la jornada del {$data['date']} sin avance (" . self::m($current) . ')' . $this->fieldsSummary($log) . ". Nota: {$data['notes']}"
                : "Registró el avance del {$data['date']}: " . self::m($current) . ' → ' . self::m($depthEnd) . ' (+' . self::m($depthEnd - $current) . ')' . $this->fieldsSummary($log) . (!empty($data['notes']) ? ". Obs.: {$data['notes']}" : ''), $pile);

            return $log;
        });
    }

    /**
     * Registro de fin de jornada para varias pilas a la vez: [{pile_id, depth_end, notes}].
     */
    public function addBatch(Tower $tower, string $date, array $entries, User $user): int
    {
        $saved = 0;
        DB::transaction(function () use ($tower, $date, $entries, $user, &$saved) {
            foreach ($entries as $entry) {
                $pile = Pile::where('tower_id', $tower->id)->findOrFail($entry['pile_id']);
                $this->addProgress($pile, ['date' => $date, 'mode' => 'final', 'value' => $entry['depth_end'], 'notes' => $entry['notes'] ?? null], $user);
                $saved++;
            }
        });

        return $saved;
    }

    /** Corrige la fecha, la cota o las observaciones de un registro y recalcula los siguientes. */
    public function updateProgress(PileProgressLog $log, array $data): void
    {
        $pile = $log->pile;
        $this->assertNotPoured($pile);

        DB::transaction(function () use ($log, $pile, $data) {
            if (isset($data['depth_end']) && abs((float) $data['depth_end'] - $log->depth_end) > 0.001) {
                // Bajar la cota hasta la del día anterior deja la jornada sin avance (lo valida el controlador)
                $this->assertDepth($pile, (float) $data['depth_end'], max(0, (float) $log->depth_start - 0.001));
            }
            $date = $log->date->toDateString();
            $log->fill([
                ...array_intersect_key($data, array_flip(['date', 'depth_end', 'notes'])),
                ...$this->fieldValues($data, $log),
            ]);
            $this->syncSupport($log, $data);
            $this->syncPhoto($log, $data);
            $log->save();
            $changes = AuditService::diff($log, [
                'date' => 'Fecha', 'depth_end' => 'Cota alcanzada', 'notes' => 'Observaciones', 'material_id' => 'Material',
                'stone_removal' => 'Desembombe de piedra', 'mining_inches' => 'Pulgadas de minería', 'mochos' => 'Excavación de mochos',
                'support_name' => 'Soporte de mochos', 'photo_name' => 'Foto',
            ], fn ($field, $value) => match (true) {
                $field === 'material_id' && $value => PileMaterial::find($value)?->name,
                $field === 'mochos' && $value !== null => $value ? 'Sí' : 'No',
                default => null,
            });
            $this->recompute($pile, true);
            if ($changes) {
                $this->audit('progress_updated', "Corrigió el avance del {$date}", $pile, $changes);
            }
        });
    }

    public function deleteProgress(PileProgressLog $log): void
    {
        $pile = $log->pile;
        $this->assertNotPoured($pile);

        DB::transaction(function () use ($log, $pile) {
            $log->delete();
            foreach ([$log->support_path, $log->photo_path] as $path) {
                if ($path) {
                    Storage::disk('public')->delete($path);
                }
            }
            $this->recompute($pile);
            $this->audit('progress_deleted', "Eliminó el avance del {$log->date->toDateString()}: " . self::m($log->depth_start) . ' → ' . self::m($log->depth_end) . ' (+' . self::m($log->advance) . ')', $pile);
        });
    }

    /**
     * Recalcula el avance de cada registro (cota inicial = cota final del anterior), la profundidad actual
     * y el estado. Con $strict, falla si después de una corrección alguna jornada queda con avance negativo.
     */
    public function recompute(Pile $pile, bool $strict = false): void
    {
        $logs = $pile->logs()->get();
        $previous = 0.0;

        foreach ($logs as $log) {
            $advance = round($log->depth_end - $previous, 2);
            if ($strict && $advance < 0) {
                throw ValidationException::withMessages([
                    'depth_end' => "Con esa corrección, el registro del {$log->date->toDateString()} quedaría con avance negativo ({$advance} m).",
                ]);
            }
            $log->forceFill(['depth_start' => $previous, 'advance' => $advance])->saveQuietly();
            $previous = (float) $log->depth_end;
        }

        $poured = $pile->pour()->exists();
        $depth = $logs->isEmpty() ? 0.0 : (float) $logs->last()->depth_end;

        $pile->forceFill([
            'current_depth' => $depth,
            'started_at' => $logs->first()?->date,
            'status' => $pile->statusFor($depth, $poured),
        ])->save();
    }

    /**
     * Datos de la jornada además de la cota: material encontrado, desembombe de piedra, pulgadas de minería
     * y si hubo excavación de mochos. En una corrección solo cambia lo que llega.
     */
    private function fieldValues(array $data, ?PileProgressLog $log = null): array
    {
        $values = array_intersect_key($data, array_flip(['material_id', 'stone_removal', 'mining_inches', 'mochos']));
        if (array_key_exists('mochos', $values)) {
            $values['mochos'] = filter_var($values['mochos'], FILTER_VALIDATE_BOOLEAN);
        }
        if (!empty($values['material_id']) && ($log?->material_id !== (int) $values['material_id'])
            && !PileMaterial::whereKey($values['material_id'])->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['material_id' => 'El material no existe o está inactivo.']);
        }

        return $values;
    }

    /**
     * Soporte de la excavación de mochos: es obligatorio cuando hubo mochos y se borra cuando no.
     */
    private function syncSupport(PileProgressLog $log, array $data): void
    {
        $file = $data['support'] ?? null;

        if (!$log->mochos) {
            if ($log->support_path) {
                Storage::disk('public')->delete($log->support_path);
            }
            $log->forceFill(['support_path' => null, 'support_name' => null]);
        } elseif ($file instanceof UploadedFile) {
            $old = $log->support_path;
            $log->forceFill([
                'support_path' => $file->store("pilas/soportes/{$log->pile_id}", 'public'),
                'support_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            ]);
            if ($old) {
                Storage::disk('public')->delete($old);
            }
        } elseif (!$log->support_path) {
            throw ValidationException::withMessages(['support' => 'Hubo excavación de mochos: adjunta el soporte.']);
        }

    }

    /** Foto opcional de la jornada: se reemplaza si llega otra y se quita con remove_photo. */
    private function syncPhoto(PileProgressLog $log, array $data): void
    {
        $file = $data['photo'] ?? null;
        $old = $log->photo_path;

        if ($file instanceof UploadedFile) {
            $log->forceFill([
                'photo_path' => $file->store("pilas/fotos/{$log->pile_id}", 'public'),
                'photo_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            ]);
        } elseif (filter_var($data['remove_photo'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $log->forceFill(['photo_path' => null, 'photo_name' => null]);
        } else {
            return;
        }

        if ($old) {
            Storage::disk('public')->delete($old);
        }
    }

    private function fieldsSummary(PileProgressLog $log): string
    {
        $parts = array_filter([
            $log->material_id ? 'Material: ' . PileMaterial::find($log->material_id)?->name : null,
            $log->stone_removal !== null ? "Desembombe de piedra: {$log->stone_removal}" : null,
            $log->mining_inches !== null ? "Minería: {$log->mining_inches}\"" : null,
            $log->mochos ? 'Con excavación de mochos' : null,
            $log->photo_path ? 'Con foto' : null,
        ]);

        return $parts ? '. ' . implode(' · ', $parts) : '';
    }

    // ---------------------------------------------------------------- Catálogo de materiales

    public function materials(bool $onlyActive = false): Collection
    {
        return PileMaterial::query()
            ->when($onlyActive, fn ($q) => $q->where('is_active', true))
            ->withCount('logs as uses')
            ->orderBy('sort')->orderBy('name')
            ->get(['id', 'name', 'color', 'description', 'is_active', 'sort']);
    }

    public function saveMaterial(array $data, ?PileMaterial $material = null): PileMaterial
    {
        $name = trim($data['name'] ?? $material?->name ?? '');
        $exists = PileMaterial::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($material, fn ($q) => $q->whereKeyNot($material->id))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => "Ya existe el material «{$name}»."]);
        }

        $material ??= new PileMaterial(['sort' => (int) PileMaterial::max('sort') + 1]);
        $material->fill([...$data, 'name' => $name])->save();

        return $material->loadCount('logs as uses');
    }

    /** Un material ya usado en jornadas no se borra: se desactiva para que no salga en la lista. */
    public function deleteMaterial(PileMaterial $material): string
    {
        if ($material->logs()->exists()) {
            $material->update(['is_active' => false]);

            return "«{$material->name}» ya se usó en registros de excavación; se desactivó en lugar de eliminarse.";
        }
        $material->delete();

        return "Material «{$material->name}» eliminado.";
    }

    // ---------------------------------------------------------------- Acero

    /** Instalación del acero: solo con la excavación terminada y antes del vaciado. */
    public function registerSteel(Pile $pile, array $data): void
    {
        $this->assertNotPoured($pile);
        if ((float) $pile->current_depth < (float) $pile->target_depth) {
            throw ValidationException::withMessages([
                'pile' => "La pila va en {$pile->current_depth} m y la cota de diseño es {$pile->target_depth} m. El acero se registra cuando termina la excavación.",
            ]);
        }

        DB::transaction(function () use ($pile, $data) {
            $pile->forceFill(['steel_installed_at' => $data['date'], 'steel_notes' => $data['notes'] ?? null])->save();
            $this->recompute($pile);
            $this->audit('steel_added', "Registró la instalación del acero el {$data['date']}" . (!empty($data['notes']) ? ". Obs.: {$data['notes']}" : ''), $pile);
        });
    }

    public function deleteSteel(Pile $pile): void
    {
        $this->assertNotPoured($pile);
        DB::transaction(function () use ($pile) {
            $date = $pile->steel_installed_at?->toDateString();
            $pile->forceFill(['steel_installed_at' => null, 'steel_notes' => null])->save();
            $this->recompute($pile);
            $this->audit('steel_deleted', "Quitó el registro de acero instalado ({$date})", $pile);
        });
    }

    // ---------------------------------------------------------------- Vaciado

    public function registerPour(Pile $pile, array $data, User $user): PilePour
    {
        if ($pile->pour()->exists()) {
            throw ValidationException::withMessages(['pile' => 'Esta pila ya tiene un vaciado registrado. Elimínalo primero para registrarlo de nuevo.']);
        }
        if ((float) $pile->current_depth < (float) $pile->target_depth) {
            throw ValidationException::withMessages([
                'pile' => "La pila va en {$pile->current_depth} m y la cota de diseño es {$pile->target_depth} m. Registra primero el avance hasta la cota de diseño (o ajústala en Parametrización).",
            ]);
        }

        return DB::transaction(function () use ($pile, $data, $user) {
            $pour = $pile->pour()->create([
                ...array_intersect_key($data, array_flip(['date', 'actual_volume', 'fc', 'slump', 'remision', 'supplier', 'notes'])),
                'theoretical_volume' => $pile->theoreticalVolume(),
                'user_id' => $user->id,
            ]);
            $this->recompute($pile);
            $this->audit('pour_added', "Registró el vaciado del {$data['date']}: {$pour->actual_volume} m³ reales / {$pour->theoretical_volume} m³ teóricos"
                . ($pour->remision ? ", remisión {$pour->remision}" : '') . ($pour->supplier ? ", {$pour->supplier}" : ''), $pile);

            return $pour;
        });
    }

    public function deletePour(Pile $pile): void
    {
        DB::transaction(function () use ($pile) {
            $pour = $pile->pour()->first();
            $pile->pour()->delete();
            $this->recompute($pile);
            if ($pour) {
                $this->audit('pour_deleted', "Eliminó el vaciado del {$pour->date->toDateString()} ({$pour->actual_volume} m³, remisión " . ($pour->remision ?: '—') . ')', $pile);
            }
        });
    }

    // ---------------------------------------------------------------- Parametrización

    /** Campos de la pila que se pueden parametrizar. */
    private const PILE_FIELDS = [
        'code', 'number', 'name', 'axis_x', 'axis_y', 'x', 'y', 'type', 'shaft_d', 'bell_d', 'casing_d', 'target_depth', 'bell_start_depth',
    ];

    public function createPile(Tower $tower, array $data): Pile
    {
        $layout = PileLayout::where('tower_id', $tower->id)->first();
        $this->assertUniqueCode($tower->id, $data['code']);
        $this->assertUniqueNumber($tower->id, $data['number'] ?? null);

        $pile = new Pile([
            'target_depth' => $layout?->default_target_depth ?? 19.5,
            'bell_start_depth' => $layout?->default_bell_start_depth ?? 18,
            ...array_intersect_key($data, array_flip(self::PILE_FIELDS)),
            'tower_id' => $tower->id,
            'current_depth' => 0,
            'status' => Pile::STATUS_PENDING,
        ]);
        $this->assertBell($pile);
        $pile->save();
        $this->audit('created', "Creó la pila {$pile->code} ({$pile->type}, fuste Ø{$pile->shaft_d}, campana Ø" . ($pile->bell_d ?? '—') . ", X {$pile->x} / Y {$pile->y})", $pile);

        return $pile;
    }

    public function updatePile(Pile $pile, array $data): void
    {
        if (isset($data['code']) && $data['code'] !== $pile->code) {
            $this->assertUniqueCode($pile->tower_id, $data['code'], $pile->id);
        }
        if (!empty($data['number']) && $data['number'] !== $pile->number) {
            $this->assertUniqueNumber($pile->tower_id, $data['number'], $pile->id);
        }

        DB::transaction(function () use ($pile, $data) {
            $pile->fill(array_intersect_key($data, array_flip(self::PILE_FIELDS)));
            $this->assertBell($pile);
            $pile->save();
            $changes = AuditService::diff($pile, self::PILE_LABELS);
            $this->recompute($pile);
            if ($changes) {
                $this->audit('updated', "Modificó la pila {$pile->code}", $pile, $changes);
            }
        });
    }

    /** Elimina una pila mal creada. Si ya tiene excavación o vaciado registrados no se permite. */
    public function deletePile(Pile $pile): void
    {
        if ($pile->logs()->exists() || $pile->pour()->exists()) {
            throw ValidationException::withMessages(['pile' => "La pila {$pile->code} ya tiene avance registrado; elimina primero sus registros."]);
        }
        $pile->delete();
        $this->audit('deleted', "Eliminó la pila {$pile->code} (X {$pile->x} / Y {$pile->y})", $pile);
    }

    /**
     * Ejes de la planta. Se ordenan por posición y la cota entre ejes se calcula sola.
     * Las pilas conservan sus coordenadas.
     */
    public function updateAxes(Tower $tower, array $axesX, array $axesY): PileLayout
    {
        $normalize = function (array $axes): array {
            $sorted = collect($axes)->map(fn ($a) => ['name' => trim($a['name']), 'pos' => round((float) $a['pos'], 3)])->sortBy('pos')->values();
            $names = $sorted->pluck('name');
            if ($names->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['axes' => 'Hay ejes con el mismo nombre: ' . $names->duplicates()->unique()->implode(', ') . '.']);
            }

            return $sorted->map(fn ($a, $i) => [
                ...$a,
                'dim' => isset($sorted[$i + 1]) ? number_format($sorted[$i + 1]['pos'] - $a['pos'], 2, '.', '') : '',
            ])->all();
        };

        $current = PileLayout::where('tower_id', $tower->id)->first();
        $text = fn (?array $axes) => collect($axes ?? [])->map(fn ($a) => "{$a['name']}@{$a['pos']}")->implode(', ') ?: null;
        $x = $normalize($axesX);
        $y = $normalize($axesY);
        $changes = array_values(array_filter([
            $text($current?->axes_x) !== $text($x) ? ['field' => 'axes_x', 'label' => 'Ejes (letras)', 'old' => $text($current?->axes_x), 'new' => $text($x)] : null,
            $text($current?->axes_y) !== $text($y) ? ['field' => 'axes_y', 'label' => 'Ejes (números)', 'old' => $text($current?->axes_y), 'new' => $text($y)] : null,
        ]));

        $layout = PileLayout::updateOrCreate(['tower_id' => $tower->id], ['axes_x' => $x, 'axes_y' => $y]);
        if ($changes) {
            $this->audit('axes_updated', 'Actualizó los ejes de la planta (' . count($x) . ' + ' . count($y) . ')', $tower, $changes);
        }

        return $layout;
    }

    /** Copia ejes, perfil geotécnico y pilas (sin avance) de otra torre a una torre sin pilas. */
    public function copyGeometry(Tower $target, Tower $source): int
    {
        if ($source->id === $target->id) {
            throw ValidationException::withMessages(['source_tower_id' => 'Elige una torre distinta.']);
        }
        if (Pile::where('tower_id', $target->id)->exists()) {
            throw ValidationException::withMessages(['source_tower_id' => "{$target->name} ya tiene pilas cargadas."]);
        }
        $piles = Pile::where('tower_id', $source->id)->get();
        if ($piles->isEmpty()) {
            throw ValidationException::withMessages(['source_tower_id' => "{$source->name} no tiene pilas para copiar."]);
        }

        return DB::transaction(function () use ($target, $source, $piles) {
            $layout = PileLayout::where('tower_id', $source->id)->first();
            PileLayout::updateOrCreate(['tower_id' => $target->id], [
                'axes_x' => $layout?->axes_x ?? [],
                'axes_y' => $layout?->axes_y ?? [],
                'default_target_depth' => $layout?->default_target_depth ?? 19.5,
                'default_bell_start_depth' => $layout?->default_bell_start_depth ?? 18,
                'template' => $layout?->template,
            ]);

            PileStratum::where('tower_id', $target->id)->delete();
            foreach (PileStratum::where('tower_id', $source->id)->orderBy('sort')->get() as $s) {
                PileStratum::create([...$s->only(['name', 'depth_start', 'depth_end', 'color', 'pattern', 'sort']), 'tower_id' => $target->id]);
            }

            foreach ($piles as $p) {
                Pile::create([
                    ...$p->only(self::PILE_FIELDS),
                    'tower_id' => $target->id,
                    'current_depth' => 0,
                    'status' => Pile::STATUS_PENDING,
                ]);
            }

            $this->audit('geometry_copied', "Copió la planta de {$source->name}: {$piles->count()} pilas, ejes y perfil geotécnico", $target);

            return $piles->count();
        });
    }

    /** Borra la geometría de la torre para volver a cargarla. Solo si nada tiene avance registrado. */
    public function clearGeometry(Tower $tower): void
    {
        $pileIds = Pile::where('tower_id', $tower->id)->pluck('id');
        if (PileProgressLog::whereIn('pile_id', $pileIds)->exists() || PilePour::whereIn('pile_id', $pileIds)->exists()) {
            throw ValidationException::withMessages(['tower' => 'La torre ya tiene avance registrado; no se puede borrar su geometría.']);
        }

        DB::transaction(function () use ($tower) {
            $count = Pile::where('tower_id', $tower->id)->count();
            $this->audit('geometry_cleared', "Borró la planta de cimentación ({$count} pilas, ejes y estratos) para volver a cargarla", $tower);
            Pile::where('tower_id', $tower->id)->delete();
            PileStratum::where('tower_id', $tower->id)->delete();
            PileLayout::where('tower_id', $tower->id)->delete();
        });
    }

    private function assertUniqueCode(int $towerId, string $code, ?int $ignoreId = null): void
    {
        $exists = Pile::where('tower_id', $towerId)->where('code', $code)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['code' => "Ya existe una pila {$code} en esta torre."]);
        }
    }

    private function assertUniqueNumber(int $towerId, ?string $number, ?int $ignoreId = null): void
    {
        if (!$number) {
            return;
        }
        $exists = Pile::where('tower_id', $towerId)->where('number', $number)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['number' => "Ya existe una pila {$number} en esta torre."]);
        }
    }

    private function assertBell(Pile $pile): void
    {
        if ($pile->bell_start_depth > $pile->target_depth) {
            throw ValidationException::withMessages(['bell_start_depth' => 'El inicio de campana no puede ser mayor que la cota de diseño.']);
        }
    }

    /** Aplica la cota de diseño y el inicio de campana a todas las pilas de la torre. */
    public function applyDepthsToAll(Tower $tower, float $target, float $bellStart): int
    {
        if ($bellStart > $target) {
            throw ValidationException::withMessages(['bell_start_depth' => 'El inicio de campana no puede ser mayor que la cota de diseño.']);
        }

        return DB::transaction(function () use ($tower, $target, $bellStart) {
            PileLayout::updateOrCreate(['tower_id' => $tower->id], ['default_target_depth' => $target, 'default_bell_start_depth' => $bellStart]);
            $piles = Pile::where('tower_id', $tower->id)->get();
            foreach ($piles as $pile) {
                $pile->forceFill(['target_depth' => $target, 'bell_start_depth' => $bellStart])->save();
                $this->recompute($pile);
            }
            $this->audit('depths_applied', "Aplicó cota de diseño {$target} m e inicio de campana {$bellStart} m a las {$piles->count()} pilas", $tower);

            return $piles->count();
        });
    }

    /** Reemplaza el perfil geotécnico de la torre. */
    public function replaceStrata(Tower $tower, array $strata): Collection
    {
        $sorted = collect($strata)->sortBy('depth_start')->values();
        foreach ($sorted as $i => $s) {
            if ($s['depth_end'] <= $s['depth_start']) {
                throw ValidationException::withMessages(["strata.$i.depth_end" => "En «{$s['name']}» la profundidad final debe ser mayor que la inicial."]);
            }
        }

        DB::transaction(function () use ($tower, $sorted) {
            $before = PileStratum::where('tower_id', $tower->id)->orderBy('sort')->get()
                ->map(fn ($s) => "{$s->name} ({$s->depth_start}–{$s->depth_end})")->implode('; ');
            $after = $sorted->map(fn ($s) => "{$s['name']} ({$s['depth_start']}–{$s['depth_end']})")->implode('; ');
            if ($before !== $after) {
                $this->audit('strata_updated', "Actualizó el perfil geotécnico ({$sorted->count()} estratos)", $tower, [
                    ['field' => 'strata', 'label' => 'Estratos', 'old' => $before ?: null, 'new' => $after ?: null],
                ]);
            }
            PileStratum::where('tower_id', $tower->id)->delete();
            foreach ($sorted as $i => $s) {
                PileStratum::create([
                    'tower_id' => $tower->id,
                    'name' => $s['name'],
                    'depth_start' => $s['depth_start'],
                    'depth_end' => $s['depth_end'],
                    'color' => $s['color'] ?? null,
                    'pattern' => $s['pattern'] ?? null,
                    'sort' => $i,
                ]);
            }
        });

        return PileStratum::where('tower_id', $tower->id)->orderBy('sort')->get();
    }

    /** Carga la planta, el perfil y las pilas de una plantilla en una torre que aún no tiene pilas. */
    public function loadTemplate(Tower $tower, string $key): int
    {
        $class = self::TEMPLATES[$key] ?? null;
        if (!$class) {
            throw ValidationException::withMessages(['template' => 'La plantilla no existe.']);
        }
        if (Pile::where('tower_id', $tower->id)->exists()) {
            throw ValidationException::withMessages(['template' => 'Esta torre ya tiene pilas cargadas.']);
        }

        return DB::transaction(function () use ($tower, $class, $key) {
            $layout = $class::layout();
            PileLayout::updateOrCreate(['tower_id' => $tower->id], [...$layout, 'template' => $key]);

            PileStratum::where('tower_id', $tower->id)->delete();
            foreach ($class::strata() as $i => $s) {
                PileStratum::create([...$s, 'tower_id' => $tower->id, 'sort' => $i]);
            }

            foreach ($class::piles() as $p) {
                Pile::create([
                    ...$p,
                    'tower_id' => $tower->id,
                    'target_depth' => $layout['default_target_depth'],
                    'bell_start_depth' => $layout['default_bell_start_depth'],
                ]);
            }

            $this->audit('geometry_loaded', 'Cargó la planta desde la plantilla «' . $class::LABEL . '»: ' . count($class::piles()) . ' pilas, ' . count($layout['axes_x']) . ' + ' . count($layout['axes_y']) . ' ejes', $tower);

            return count($class::piles());
        });
    }

    // ---------------------------------------------------------------- Auditoría

    /** Etiquetas de los campos de la pila en el historial. */
    private const PILE_LABELS = [
        'code' => 'Código', 'number' => 'Número de obra', 'name' => 'Nombre', 'axis_x' => 'Ejes (letra)', 'axis_y' => 'Ejes (número)', 'x' => 'X (m)', 'y' => 'Y (m)',
        'type' => 'Tipo', 'shaft_d' => 'Ø fuste', 'bell_d' => 'Ø campana', 'casing_d' => 'Ø camisa',
        'target_depth' => 'Cota de diseño', 'bell_start_depth' => 'Inicio de campana',
    ];

    private function audit(string $action, string $description, Pile|Tower $subject, ?array $changes = null): void
    {
        $tower = $subject instanceof Pile ? Tower::find($subject->tower_id) : $subject;
        AuditService::record('pilas', $action, $description, $subject, [
            'project_id' => $tower?->project_id,
            'tower_id' => $tower?->id,
            'subject_label' => $subject instanceof Pile ? "Pila {$subject->code} · {$tower?->name}" : $tower?->name,
        ], $changes);
    }

    private static function m(float $v): string
    {
        return number_format($v, 2, '.', '') . ' m';
    }

    // ---------------------------------------------------------------- Reglas

    private function assertNotPoured(Pile $pile): void
    {
        if ($pile->pour()->exists()) {
            throw ValidationException::withMessages(['pile' => 'La pila ya está vaciada; elimina el vaciado para modificar la excavación.']);
        }
    }

    private function assertDepth(Pile $pile, float $depthEnd, float $current): void
    {
        $max = (float) $pile->target_depth + 3;
        if ($depthEnd <= $current) {
            throw ValidationException::withMessages(['value' => "La cota debe ser mayor que la actual ({$current} m)."]);
        }
        if ($depthEnd > $max) {
            throw ValidationException::withMessages(['value' => "La cota {$depthEnd} m supera la profundidad de diseño ({$pile->target_depth} m) por más de 3 m. Revisa el dato o ajusta la cota de diseño."]);
        }
    }
}
