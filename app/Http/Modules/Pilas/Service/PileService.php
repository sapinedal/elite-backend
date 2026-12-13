<?php

namespace App\Http\Modules\Pilas\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Pilas\Models\PileLayout;
use App\Http\Modules\Pilas\Models\PileProgressLog;
use App\Http\Modules\Pilas\Models\PilePour;
use App\Http\Modules\Pilas\Models\PileStratum;
use App\Http\Modules\Pilas\Templates\SanMiguelTorre3;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
        $piles = Pile::where('tower_id', $tower->id)->with(['logs', 'pour'])->orderBy('code')->get();
        $today = Carbon::today()->toDateString();

        $rows = $piles->map(fn (Pile $p) => $this->pileSummary($p));

        $targetMeters = $piles->sum('target_depth');
        $dugMeters = $piles->sum('current_depth');
        $todayMeters = $piles->flatMap->logs->filter(fn ($l) => $l->date->toDateString() === $today)->sum('advance');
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
                'poured_volume' => round($piles->pluck('pour')->filter()->sum('actual_volume'), 2),
            ],
            'templates' => collect(self::TEMPLATES)->map(fn ($class, $key) => ['key' => $key, 'label' => $class::LABEL])->values(),
            'statuses' => Pile::STATUSES,
        ];
    }

    public function pileDetail(Pile $pile): array
    {
        $pile->load(['logs.user:id,name', 'pour.user:id,name']);

        return [
            ...$this->pileSummary($pile),
            'logs' => $pile->logs->map(fn (PileProgressLog $l) => [
                'id' => $l->id,
                'date' => $l->date->toDateString(),
                'depth_start' => $l->depth_start,
                'depth_end' => $l->depth_end,
                'advance' => $l->advance,
                'notes' => $l->notes,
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
        $logs = $pile->relationLoaded('logs') ? $pile->logs : $pile->logs()->get();
        $pour = $pile->relationLoaded('pour') ? $pile->pour : $pile->pour()->first();

        $depth = (float) $pile->current_depth;
        $target = (float) $pile->target_depth;
        $workingDays = $logs->map(fn ($l) => $l->date->toDateString())->unique()->count();
        $avg = $workingDays > 0 ? $depth / $workingDays : 0;
        $remaining = max(0, $target - $depth);
        $etaDays = null;
        $etaDate = null;

        if (!in_array($pile->status, [Pile::STATUS_DONE, Pile::STATUS_POURED], true) && $avg > 0) {
            $etaDays = (int) ceil($remaining / $avg);
            $etaDate = Carbon::today()->addDays($etaDays)->toDateString();
        }

        return [
            'id' => $pile->id,
            'code' => $pile->code,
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
            'last_date' => $logs->last()?->date->toDateString(),
            'working_days' => $workingDays,
            'avg_m_per_day' => round($avg, 2),
            'eta_days' => $etaDays,
            'eta_date' => $etaDate,
            'theoretical_volume' => $pile->theoreticalVolume(),
            'poured_at' => $pour?->date->toDateString(),
            'today_advance' => round($logs->filter(fn ($l) => $l->date->isToday())->sum('advance'), 2),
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

            $depthEnd = $data['mode'] === 'delta' ? $current + (float) $data['value'] : (float) $data['value'];
            $this->assertDepth($pile, $depthEnd, $current);

            $log = $pile->logs()->create([
                'date' => $data['date'],
                'depth_start' => $current,
                'depth_end' => round($depthEnd, 2),
                'advance' => round($depthEnd - $current, 2),
                'notes' => $data['notes'] ?? null,
                'user_id' => $user->id,
            ]);

            $this->recompute($pile);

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
            if (isset($data['depth_end'])) {
                $this->assertDepth($pile, (float) $data['depth_end'], 0);
            }
            $log->fill(array_intersect_key($data, array_flip(['date', 'depth_end', 'notes'])))->save();
            $this->recompute($pile, true);
        });
    }

    public function deleteProgress(PileProgressLog $log): void
    {
        $pile = $log->pile;
        $this->assertNotPoured($pile);

        DB::transaction(function () use ($log, $pile) {
            $log->delete();
            $this->recompute($pile);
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

            return $pour;
        });
    }

    public function deletePour(Pile $pile): void
    {
        DB::transaction(function () use ($pile) {
            $pile->pour()->delete();
            $this->recompute($pile);
        });
    }

    // ---------------------------------------------------------------- Parametrización

    public function updatePile(Pile $pile, array $data): void
    {
        DB::transaction(function () use ($pile, $data) {
            $pile->fill(array_intersect_key($data, array_flip([
                'name', 'type', 'shaft_d', 'bell_d', 'casing_d', 'target_depth', 'bell_start_depth',
            ])));
            if ($pile->bell_start_depth > $pile->target_depth) {
                throw ValidationException::withMessages(['bell_start_depth' => 'El inicio de campana no puede ser mayor que la cota de diseño.']);
            }
            $pile->save();
            $this->recompute($pile);
        });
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

            return count($class::piles());
        });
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
