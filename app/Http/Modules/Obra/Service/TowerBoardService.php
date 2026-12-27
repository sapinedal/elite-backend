<?php

namespace App\Http\Modules\Obra\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Contratacion\Models\ContratacionContract;
use App\Http\Modules\Documental\Models\ProjectDocumentLink;
use App\Http\Modules\Documental\Service\DocumentalService;
use App\Http\Modules\Documental\Service\ProjectDocumentService;
use App\Http\Modules\Ftra\Service\FtraRecordService;
use App\Http\Modules\Ftra\Service\FtraWorkflow;
use App\Http\Modules\Obra\Models\CostComparison;
use App\Http\Modules\Obra\Models\QuantityMemory;
use App\Http\Modules\Obra\Models\RoadmapItem;
use App\Http\Modules\Obra\Models\ScheduleActivity;
use App\Http\Modules\Obra\Models\SiteLog;
use App\Http\Modules\Obra\Models\TowerBoard;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Pilas\Models\PilePour;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Tablero resumen de un centro de costos. Reúne lo que ya registran los demás módulos; lo que ELITE no mide se toma
 * del valor y la meta que registra quien administra el tablero. Sin valor o sin meta, el indicador queda «sin dato».
 */
class TowerBoardService
{
    /** Quien no ve el comparativo de gerencia tampoco ve costos en el tablero. */
    public const COST_PERMISSION = 'comparativo_gerencia.ver';

    /** Indicadores que se comparan con una meta: nombre, si conviene que sea menor, y si es de costos. */
    public const TARGETS = [
        'costo' => ['Costo ejecutado', 'menor'],
        'concreto' => ['Desperdicio de concreto', 'menor'],
        'acero' => ['Desperdicio de acero', 'menor'],
        'acabados' => ['Desperdicio de acabados', 'menor'],
        'cilindros' => ['Resultados de cilindros', 'mayor'],
        'pilas' => ['Seguimiento de pilas', 'mayor'],
        'croma' => ['Seguimiento CROMA', 'mayor'],
        'gestion' => ['Sistema de gestión', 'mayor'],
    ];

    /** Los comités son semanales: días desde la última acta para seguir en meta o en atención. */
    private const MINUTES_DAYS = [10, 20];

    private const FTRA_PENDING_DAYS = 7;

    private const LOG_DAYS = 3;

    public function __construct(
        private ScheduleService $schedule,
        private SiteLogService $logs,
        private ProjectDocumentService $documents,
        private DocumentalService $documental,
        private FtraRecordService $ftra,
    ) {
    }

    public function show(Tower $tower, User $user): array
    {
        $this->documental->setActiveProject((int) $tower->project_id);
        $today = Carbon::today('America/Bogota');
        $costs = $user->can(self::COST_PERMISSION);
        $board = TowerBoard::firstWhere('tower_id', $tower->id);
        $settings = $board?->indicators ?? [];
        if (!$costs) {
            unset($settings['costo']);
        }

        $schedule = $this->schedule->dashboard($tower);
        $policies = $user->can('contratacion.ver')
            ? $this->documents->contractorPolicies((int) $tower->project_id)->where('tower.id', $tower->id)->values()
            : null;
        $cut = $costs ? CostComparison::where('tower_id', $tower->id)->orderByDesc('period')->first() : null;
        $ftra = $this->ftraSummary($tower, $today);
        $memories = QuantityMemory::where('tower_id', $tower->id)->orderBy('name')->get()
            ->filter(fn (QuantityMemory $m) => $this->canRead($user, $m->path))
            ->map(fn (QuantityMemory $m) => $m->only(['id', 'name', 'path', 'status']))->values();
        $lastLog = SiteLog::where('tower_id', $tower->id)->max('date');

        return [
            'tower' => ['id' => $tower->id, 'name' => $tower->name],
            'today' => $today->toDateString(),
            'can_see_costs' => $costs,
            'budget' => $costs ? $this->budget($tower, $board?->budget ?? [], $cut) : null,
            'progress' => collect($schedule['summary'])->only(['planned', 'progress', 'difference', 'status', 'count']),
            'chapters' => collect($schedule['chapters'])->whereNotNull('progress')->values(),
            'activities' => $this->activities(collect($schedule['activities']), $today->toDateString()),
            'milestones' => $this->milestones($schedule, $today->toDateString()),
            'news' => $this->logs->news($tower, 5),
            'ftra' => $ftra,
            'indicators' => $this->indicators($tower, $user, $schedule['summary'], $settings, $policies, $ftra, $costs, $today),
            'settings' => ['budget' => $costs ? (object) ($board?->budget ?? []) : null, 'indicators' => (object) $settings],
            'memories' => $memories,
            'alerts' => $this->alerts(collect($schedule['activities']), $policies, $cut, $ftra, $memories, $lastLog ? substr($lastLog, 0, 10) : null, $today),
            'roadmap' => RoadmapItem::where('project_id', $tower->project_id)->orderBy('id')->get(['id', 'title', 'status']),
        ];
    }

    public function saveSettings(Tower $tower, array $data, User $user): void
    {
        $board = TowerBoard::firstOrNew(['tower_id' => $tower->id]);
        $indicators = array_filter(
            array_intersect_key($data['indicators'] ?? [], self::TARGETS),
            fn (array $i) => array_filter($i, fn ($v) => $v !== null && $v !== '') !== []
        );
        foreach ($indicators as $key => $i) {
            if (isset($i['target'], $i['limit']) && (self::TARGETS[$key][1] === 'menor' ? $i['limit'] < $i['target'] : $i['limit'] > $i['target'])) {
                throw ValidationException::withMessages(["indicators.{$key}.limit" => self::TARGETS[$key][0] . ': el límite de atención debe ser ' . (self::TARGETS[$key][1] === 'menor' ? 'mayor' : 'menor') . ' que la meta.']);
            }
        }

        if ($user->can(self::COST_PERMISSION)) {
            $board->budget = array_filter($data['budget'] ?? [], fn ($v) => $v !== null && $v !== '');
        } else {
            // No ve los costos: se conservan como estaban
            unset($indicators['costo']);
            $indicators += array_intersect_key($board->indicators ?? [], ['costo' => true]);
        }
        $board->indicators = $indicators;
        $board->save();
    }

    public function saveMemory(Tower $tower, array $data, User $user, ?QuantityMemory $memory = null): void
    {
        $this->documental->setActiveProject((int) $tower->project_id);
        $data['path'] = $this->documental->normalizePath($data['path']);
        if (!$this->canRead($user, $data['path']) || !$this->documental->getDisk()->exists($data['path'])) {
            throw ValidationException::withMessages(['path' => 'Elige un archivo del repositorio.']);
        }
        ($memory ?? new QuantityMemory(['tower_id' => $tower->id]))->fill($data)->save();
    }

    private function canRead(User $user, string $path): bool
    {
        return $user->can('documental.ver') && $this->documental->getUserPermissionsForPath($user, $path)['can_read'];
    }

    /** El último corte del comparativo manda; el valor registrado a mano se usa mientras la torre no tenga cortes. */
    private function budget(Tower $tower, array $manual, ?CostComparison $cut): array
    {
        $rows = collect($cut->data['rows'] ?? [])->where('total', '>', 0);

        return [
            'value' => $cut->data['total']['total'] ?? $manual['value'] ?? null,
            'period' => $cut?->period->format('Y-m'),
            'version' => $manual['version'] ?? ($cut ? basename($cut->source_path) : null),
            'contracts' => ContratacionContract::where('tower_id', $tower->id)->count(),
            'supplies' => $manual['supplies'] ?? null,
            'chapters' => $manual['chapters'] ?? ($rows->count() ?: null),
            'top' => $rows->sortByDesc('total')->take(6)->map(fn (array $r) => ['name' => $r['name'], 'total' => $r['total'], 'share' => $r['share']])->values(),
        ];
    }

    /** En ejecución: ya tiene avance. Pendiente: debió empezar y sigue en cero. No iniciada: empieza después de hoy. */
    private function activities(Collection $all, string $today): array
    {
        $open = $all->where('type', ScheduleActivity::TYPE_ACTIVITY)->where('status', '!=', 'completada');
        $groups = [
            'en_ejecucion' => $open->filter(fn (array $a) => $a['progress'] > 0),
            'pendientes' => $open->filter(fn (array $a) => $a['progress'] <= 0 && $a['start_date'] <= $today),
            'no_iniciadas' => $open->filter(fn (array $a) => $a['progress'] <= 0 && $a['start_date'] > $today),
        ];

        return array_map(fn (Collection $items) => [
            'count' => $items->count(),
            'items' => $items->take(5)->map(fn (array $a) => [
                'id' => $a['id'], 'name' => $a['name'], 'start_date' => $a['start_date'], 'end_date' => $a['end_date'],
                'progress' => $a['progress'], 'planned' => $a['planned'], 'status' => $a['status'], 'responsible' => $a['responsible']['name'] ?? null,
            ])->values(),
        ], $groups);
    }

    /** Hitos del Gantt y tareas del Kanban vinculadas a la programación de la torre, por fecha. */
    private function milestones(array $schedule, string $today): Collection
    {
        $tasks = \App\Http\Modules\Tasks\Models\Task::whereIn('schedule_activity_id', collect($schedule['activities'])->pluck('id'))
            ->where('status', '!=', 'Completada')->whereDate('scheduled_end_date', '>=', $today)
            ->orderBy('scheduled_end_date')->limit(6)->get()
            ->map(fn ($t) => ['type' => 'tarea', 'id' => $t->id, 'name' => $t->title, 'date' => Carbon::parse($t->scheduled_end_date)->toDateString()]);

        return collect($schedule['summary']['next_milestones'])->map(fn (array $m) => ['type' => 'hito', ...$m])
            ->concat($tasks)->sortBy('date')->take(6)->values();
    }

    /** Último FTRA de cada formato en cada apartamento, como en la semaforización de FTRA. */
    private function ftraSummary(Tower $tower, Carbon $today): array
    {
        $latest = collect($this->ftra->unitsStatus($tower))->flatMap(fn (array $unit) => $unit['formats']);
        $pending = $latest->whereIn('status', [FtraWorkflow::STATUS_REGISTRADA, FtraWorkflow::STATUS_SEGUIMIENTO]);

        return [
            'total' => $latest->count(),
            'approved' => $latest->where('status', FtraWorkflow::STATUS_APROBADA)->count(),
            'pending' => $pending->count(),
            'returned' => $latest->whereIn('status', [FtraWorkflow::STATUS_DEVUELTA, FtraWorkflow::STATUS_RECHAZADA])->count(),
            'overdue' => $pending->filter(fn (array $f) => $f['created_at']->lt($today->copy()->subDays(self::FTRA_PENDING_DAYS)))->count(),
        ];
    }

    private function indicators(Tower $tower, User $user, array $summary, array $settings, ?Collection $policies, array $ftra, bool $costs, Carbon $today): array
    {
        $number = fn (float $n) => rtrim(rtrim(number_format($n, 1, ',', '.'), '0'), ',');
        $item = fn (string $key, string $label, ?float $value, string $status, string $detail, string $unit = '%') => compact('key', 'label', 'value', 'unit', 'status', 'detail');

        // Medido en ELITE; si no hay medición se usa el valor registrado a mano
        $pour = PilePour::whereIn('pile_id', Pile::select('id')->where('tower_id', $tower->id))
            ->selectRaw('count(*) as piles, sum(theoretical_volume) as theoretical, sum(actual_volume) as actual')->first();
        $piles = Pile::where('tower_id', $tower->id)->selectRaw('count(*) as total, sum(target_depth) as target, sum(current_depth) as dug')->first();
        $poured = Pile::where('tower_id', $tower->id)->where('status', Pile::STATUS_POURED)->count();
        $measured = [
            'concreto' => $pour->theoretical > 0
                ? [round(($pour->actual - $pour->theoretical) / $pour->theoretical * 100, 1), "En {$pour->piles} " . ($pour->piles == 1 ? 'pila vaciada' : 'pilas vaciadas')] : null,
            'pilas' => $piles->target > 0
                ? [round($piles->dug / $piles->target * 100, 1), "{$poured} de {$piles->total} vaciadas"] : null,
        ];

        $target = function (string $key) use ($settings, $measured, $costs, $item, $number) {
            [$label, $better] = self::TARGETS[$key];
            if ($key === 'costo' && !$costs) {
                return $item($key, $label, null, 'sin_dato', 'Requiere permiso de costos');
            }
            $data = $settings[$key] ?? [];
            [$value, $source] = $measured[$key] ?? [isset($data['value']) ? (float) $data['value'] : null, $data['note'] ?? null];
            $goal = isset($data['target']) ? (float) $data['target'] : null;
            if ($value === null || $goal === null) {
                return $item($key, $label, $value, 'sin_dato', implode(' · ', array_filter([$source, $value === null ? 'Sin registro' : 'Define la meta'])));
            }
            $limit = isset($data['limit']) ? (float) $data['limit'] : $goal;
            $reaches = fn (float $mark) => $better === 'menor' ? $value <= $mark : $value >= $mark;
            $status = $reaches($goal) ? 'en_meta' : ($reaches($limit) ? 'atencion' : 'fuera');

            return $item($key, $label, $value, $status, implode(' · ', array_filter([$source, 'Meta ' . ($better === 'menor' ? 'máx. ' : 'mín. ') . $number($goal) . '%'])));
        };

        $progress = $summary['progress'] === null
            ? $item('avance', 'Avance de obra', null, 'sin_dato', 'Sin programación cargada')
            : $item('avance', 'Avance de obra', $summary['progress'], $summary['status'] === 'atrasada' ? 'fuera' : $summary['status'], 'Programado ' . $number($summary['planned']) . '%');

        $ftraItem = $ftra['total'] === 0
            ? $item('ftra', 'FTRA', null, 'sin_dato', 'Sin registros')
            : $item('ftra', 'FTRA', round($ftra['approved'] / $ftra['total'] * 100, 1), $ftra['returned'] > 0 || $ftra['overdue'] > 0 ? 'atencion' : 'en_meta',
                "{$ftra['approved']} de {$ftra['total']} aprobadas" . ($ftra['returned'] ? " · {$ftra['returned']} " . ($ftra['returned'] === 1 ? 'devuelta' : 'devueltas') : ''));

        $expired = $policies?->where('status', 'vencida')->count();
        $soon = $policies?->where('status', 'por_vencer')->count();
        $dueItem = match (true) {
            $policies === null => $item('vencimientos', 'Vencimientos', null, 'sin_dato', 'Requiere permiso de contratos', ''),
            $policies->isEmpty() => $item('vencimientos', 'Vencimientos', null, 'sin_dato', 'Sin pólizas registradas', ''),
            default => $item('vencimientos', 'Vencimientos', $expired + $soon, $expired ? 'fuera' : ($soon ? 'atencion' : 'en_meta'), $expired . ($expired === 1 ? ' vencida · ' : ' vencidas · ') . $soon . ($soon === 1 ? ' vence' : ' vencen') . ' en 30 días', ''),
        };

        return [
            $progress, $target('costo'), $target('concreto'), $target('acero'), $target('acabados'), $target('cilindros'),
            $target('pilas'), $ftraItem, $this->minutes($tower, $user, $today, $item), $dueItem, $target('croma'), $target('gestion'),
        ];
    }

    /** Acta más reciente en la carpeta configurada en Documentos del proyecto. */
    private function minutes(Tower $tower, User $user, Carbon $today, callable $item): array
    {
        $label = 'Actas de comité';
        $folders = ProjectDocumentLink::where('project_id', $tower->project_id)->where('module', 'actas_comite')->where('kind', 'folder')
            ->where(fn ($q) => $q->whereNull('tower_id')->orWhere('tower_id', $tower->id))->pluck('target')
            ->filter(fn (string $path) => $this->canRead($user, $path));
        if ($folders->isEmpty()) {
            return $item('actas', $label, null, 'sin_dato', 'Sin carpeta configurada', '');
        }

        try {
            $files = collect($this->documental->searchIndex()['files'])
                ->filter(fn (array $f) => $folders->contains(fn (string $dir) => str_starts_with($f[0], "{$dir}/")));
        } catch (Throwable $e) {
            report($e);

            return $item('actas', $label, null, 'sin_dato', 'No se pudo leer el repositorio', '');
        }
        if ($files->isEmpty()) {
            return $item('actas', $label, null, 'sin_dato', 'La carpeta está vacía', '');
        }

        $days = (int) Carbon::createFromTimestamp($files->max(fn (array $f) => $f[2]), 'America/Bogota')->startOfDay()->diffInDays($today);
        [$ok, $warning] = self::MINUTES_DAYS;

        return $item('actas', $label, $files->count(), $days <= $ok ? 'en_meta' : ($days <= $warning ? 'atencion' : 'fuera'),
            'Última: ' . match ($days) { 0 => 'hoy', 1 => 'ayer', default => "hace {$days} días" }, '');
    }

    /** @return array<int, array{level: string, type: string, text: string}> */
    private function alerts(Collection $activities, ?Collection $policies, ?CostComparison $cut, array $ftra, Collection $memories, ?string $lastLog, Carbon $today): array
    {
        $alerts = collect();
        $add = fn (string $level, string $type, string $text) => $alerts->push(compact('level', 'type', 'text'));
        $plural = fn (int $n, string $one, string $many) => $n === 1 ? "1 {$one}" : "{$n} {$many}";

        foreach ($policies ?? [] as $p) {
            if ($p['status'] === 'vencida') {
                $add('alta', 'poliza', "Póliza vencida: {$p['type']} de {$p['contractor']}");
            } elseif ($p['status'] === 'por_vencer') {
                $add('media', 'poliza', "Póliza {$p['type']} de {$p['contractor']} " . ($p['days'] === 0 ? 'vence hoy' : 'vence en ' . $plural($p['days'], 'día', 'días')));
            }
        }
        foreach ($activities->where('status', 'atrasada') as $a) {
            $add('alta', 'programacion', "{$a['name']}: va en " . round($a['progress']) . '% y debería ir en ' . round($a['planned']) . '%');
        }
        foreach (collect($cut->data['rows'] ?? [])->filter(fn (array $r) => str_contains(mb_strtolower($r['status']), 'encima'))->sortByDesc('difference_value') as $r) {
            $add('media', 'presupuesto', "{$r['name']}: por encima del ideal de gerencia");
        }
        if ($ftra['returned']) {
            $add('media', 'ftra', $plural($ftra['returned'], 'FTRA devuelta por corregir', 'FTRA devueltas por corregir'));
        }
        if ($ftra['overdue']) {
            $add('media', 'ftra', $plural($ftra['overdue'], 'FTRA espera', 'FTRA esperan') . ' revisión hace más de ' . self::FTRA_PENDING_DAYS . ' días');
        }
        if ($n = $memories->where('status', 'por_confirmar')->count()) {
            $add('media', 'memorias', $plural($n, 'memoria de cantidades por confirmar', 'memorias de cantidades por confirmar'));
        }
        // Solo si la torre ya lleva bitácora
        if ($lastLog && ($days = (int) Carbon::parse($lastLog, 'America/Bogota')->diffInDays($today)) > self::LOG_DAYS) {
            $add('media', 'bitacora', "La bitácora no se registra hace {$days} días");
        }

        return $alerts->sortBy(fn (array $a) => $a['level'] === 'alta' ? 0 : 1)->values()->all();
    }
}
