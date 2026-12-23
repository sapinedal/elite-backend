<?php

namespace App\Http\Modules\Obra\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\ScheduleActivity;
use App\Http\Modules\Tasks\Models\Task;
use App\Http\Modules\Tasks\Service\TaskService;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Programación de obra (Gantt) por centro de costos, conectada con las tareas del Kanban.
 *
 * - Ejecutado: promedio del avance de las tareas vinculadas; sin tareas, el avance manual.
 * - Programado: días transcurridos sobre la duración de la actividad.
 * - Los totales ponderan cada actividad por su duración; los hitos no pesan.
 */
class ScheduleService
{
    /** Puntos de atraso (programado − ejecutado) que se toleran antes de marcar «Atrasada». */
    public const WARNING_GAP = 10;

    public const STATUSES = [
        'completada' => 'Completada',
        'no_iniciada' => 'No iniciada',
        'en_meta' => 'En meta',
        'atencion' => 'Atención',
        'atrasada' => 'Atrasada',
    ];

    public function __construct(private TaskService $tasks)
    {
    }

    public function dashboard(Tower $tower): array
    {
        $today = Carbon::today('America/Bogota');
        $activities = ScheduleActivity::where('tower_id', $tower->id)
            ->with(['responsible:id,name', 'tasks.responsible:id,name', 'predecessors:id,name,end_date'])
            ->orderBy('start_date')->orderBy('end_date')->orderBy('id')->get()
            ->map(fn (ScheduleActivity $a) => $this->present($a, $today));

        return [
            'tower' => ['id' => $tower->id, 'name' => $tower->name, 'project' => $tower->project?->only(['id', 'name'])],
            'today' => $today->toDateString(),
            'activities' => $activities->values(),
            'summary' => $this->summary($activities, $today->toDateString()),
            'chapters' => $activities->groupBy(fn (array $a) => $a['chapter'] ?? '')
                ->map(fn (Collection $items, string $chapter) => ['name' => $chapter ?: null, ...$this->totals($items)])->values(),
        ];
    }

    protected function present(ScheduleActivity $a, Carbon $today): array
    {
        $executed = $a->executed();
        $planned = $a->planned($today);

        return [
            'id' => $a->id,
            'name' => $a->name,
            'chapter' => $a->chapter,
            'type' => $a->type,
            'start_date' => $a->start_date->toDateString(),
            'end_date' => $a->end_date->toDateString(),
            'duration' => $a->duration(),
            'responsible' => $a->responsible?->only(['id', 'name']),
            'progress' => $executed,
            'manual_progress' => $a->progress,
            'planned' => $planned,
            'status' => $status = match (true) {
                $executed >= 100 => 'completada',
                $executed <= 0 && $planned <= 0 => 'no_iniciada',
                $executed >= $planned => 'en_meta',
                $planned - $executed <= self::WARNING_GAP => 'atencion',
                default => 'atrasada',
            },
            'status_label' => self::STATUSES[$status],
            'notes' => $a->notes,
            'predecessor_ids' => $a->predecessors->pluck('id')->values(),
            // Predecesoras que terminan el mismo día o después de que esta empieza
            'conflicts' => $a->predecessors->filter(fn (ScheduleActivity $p) => $p->end_date->gte($a->start_date))->pluck('name')->values(),
            'tasks' => $a->tasks->map(fn (Task $t) => $this->presentTask($t))->values(),
        ];
    }

    protected function presentTask(Task $t): array
    {
        return [
            'id' => $t->id, 'title' => $t->title, 'status' => $t->status,
            'progress' => $t->effectiveProgress(), 'responsible' => $t->responsible?->name,
        ];
    }

    /** Avance ponderado por duración. Sin actividades (solo hitos) no hay dato. */
    protected function totals(Collection $activities): array
    {
        $work = $activities->where('type', ScheduleActivity::TYPE_ACTIVITY);
        $days = $work->sum('duration');
        $weighted = fn (string $key) => $days > 0 ? round($work->sum(fn (array $a) => $a[$key] * $a['duration']) / $days, 1) : null;

        return ['planned' => $weighted('planned'), 'progress' => $weighted('progress'), 'count' => $activities->count()];
    }

    protected function summary(Collection $activities, string $today): array
    {
        $totals = $this->totals($activities);
        $gap = $totals['planned'] === null ? null : round($totals['progress'] - $totals['planned'], 1);

        return [
            ...$totals,
            'difference' => $gap,
            'status' => match (true) {
                $gap === null => null,
                $gap >= 0 => 'en_meta',
                $gap >= -self::WARNING_GAP => 'atencion',
                default => 'atrasada',
            },
            'by_status' => collect(self::STATUSES)->map(fn ($label, $key) => $activities->where('status', $key)->count()),
            // Para «Actividades de hoy» y «Próximos hitos» del tablero
            'today_ids' => $activities->filter(fn (array $a) => $a['type'] === ScheduleActivity::TYPE_ACTIVITY && $a['status'] !== 'completada' && $a['start_date'] <= $today && ($a['end_date'] >= $today || $a['progress'] > 0))->pluck('id')->values(),
            'next_milestones' => $activities->filter(fn (array $a) => $a['type'] === ScheduleActivity::TYPE_MILESTONE && $a['status'] !== 'completada')
                ->take(5)->map(fn (array $a) => ['id' => $a['id'], 'name' => $a['name'], 'date' => $a['start_date']])->values(),
        ];
    }

    /** Personas y tareas que se pueden vincular en el proyecto de la torre. */
    public function options(Tower $tower): array
    {
        $projectId = (int) $tower->project_id;

        return [
            'users' => User::orderBy('name')->get()->filter(fn (User $u) => $u->canAccessProject($projectId))
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'tasks' => Task::where('project_id', $projectId)->whereNull('schedule_activity_id')->where('status', '!=', 'Completada')
                ->with('responsible:id,name')->orderByDesc('id')->get()->map(fn (Task $t) => $this->presentTask($t)),
        ];
    }

    public function save(Tower $tower, array $data, User $user, ?ScheduleActivity $activity = null): ScheduleActivity
    {
        return DB::transaction(function () use ($tower, $data, $user, $activity) {
            // Los cambios de la torre van uno a uno: dos ediciones simultáneas podrían cerrar un ciclo de dependencias
            Tower::whereKey($tower->id)->lockForUpdate()->first();

            if ($data['type'] === ScheduleActivity::TYPE_MILESTONE) {
                $data['end_date'] = $data['start_date'];
            }
            $this->assertResponsible($tower, $data['responsible_id'] ?? null, $activity);

            $values = array_intersect_key($data, array_flip(['name', 'chapter', 'type', 'start_date', 'end_date', 'responsible_id', 'progress', 'notes']));
            if ($activity) {
                $activity->update($values);
            } else {
                $activity = ScheduleActivity::create([...$values, 'tower_id' => $tower->id]);
            }

            $this->syncPredecessors($activity, $data['predecessor_ids'] ?? []);
            $this->syncTasks($activity, $tower, $data['task_ids'] ?? [], $user);
            if ($data['create_task'] ?? false) {
                $this->createTask($activity, $tower, $user);
            }
            if ($data['shift_successors'] ?? false) {
                $this->shiftSuccessors($activity);
            }

            return $activity;
        });
    }

    public function delete(ScheduleActivity $activity, User $user): void
    {
        DB::transaction(function () use ($activity, $user) {
            // Las tareas siguen en el Kanban; se desvinculan una a una para que quede en su historial
            foreach ($activity->tasks()->get() as $task) {
                $this->tasks->updateTask($task, ['schedule_activity_id' => null], $user->id);
            }
            $activity->delete();
        });
    }

    protected function assertResponsible(Tower $tower, ?int $userId, ?ScheduleActivity $activity): void
    {
        if (!$userId || $userId === $activity?->responsible_id) {
            return;
        }
        if (!User::find($userId)?->canAccessProject((int) $tower->project_id)) {
            throw ValidationException::withMessages(['responsible_id' => 'El responsable no está activo o no pertenece al proyecto.']);
        }
    }

    protected function syncPredecessors(ScheduleActivity $activity, array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (ScheduleActivity::where('tower_id', $activity->tower_id)->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['predecessor_ids' => 'Las predecesoras deben ser del mismo centro de costos.']);
        }

        // Una predecesora no puede ser la misma actividad ni depender de ella
        $edges = DB::table('schedule_dependencies')
            ->whereIn('activity_id', ScheduleActivity::select('id')->where('tower_id', $activity->tower_id))
            ->get()->groupBy('predecessor_id');
        $reached = [$activity->id => true];
        $queue = [$activity->id];
        while ($queue) {
            foreach ($edges->get(array_shift($queue), []) as $edge) {
                if (!isset($reached[$edge->activity_id])) {
                    $reached[$edge->activity_id] = true;
                    $queue[] = $edge->activity_id;
                }
            }
        }
        if (array_intersect($ids, array_keys($reached))) {
            throw ValidationException::withMessages(['predecessor_ids' => 'Esa dependencia forma un ciclo: la predecesora ya depende de esta actividad.']);
        }

        $activity->predecessors()->sync($ids);
    }

    protected function syncTasks(ScheduleActivity $activity, Tower $tower, array $ids, User $user): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $current = $activity->tasks()->get()->keyBy('id');

        foreach ($current->except($ids) as $task) {
            $this->tasks->updateTask($task, ['schedule_activity_id' => null], $user->id);
        }

        $new = array_values(array_diff($ids, $current->keys()->all()));
        $found = Task::where('project_id', $tower->project_id)->whereNull('schedule_activity_id')->whereKey($new)->get();
        if ($found->count() !== count($new)) {
            throw ValidationException::withMessages(['task_ids' => 'Alguna tarea no es del proyecto o ya está vinculada a otra actividad.']);
        }
        foreach ($found as $task) {
            $this->tasks->updateTask($task, ['schedule_activity_id' => $activity->id], $user->id);
        }
    }

    protected function createTask(ScheduleActivity $activity, Tower $tower, User $user): void
    {
        $this->tasks->createTask([
            'project_id' => $tower->project_id,
            'title' => "{$activity->name} · {$tower->name}",
            'priority' => 'P2',
            'status' => 'Por hacer',
            'responsible_id' => $activity->responsible_id,
            'area_id' => $activity->responsible()->first()?->area_id,
            'start_date' => $activity->start_date->toDateString(),
            'scheduled_end_date' => $activity->end_date->toDateString(),
            'schedule_activity_id' => $activity->id,
        ], $user->id);
    }

    /** Corre las sucesoras que empiezan antes de que termine su predecesora, conservando su duración. */
    protected function shiftSuccessors(ScheduleActivity $activity): void
    {
        $queue = [$activity];
        while ($queue) {
            $current = array_shift($queue);
            foreach ($current->successors()->get() as $next) {
                if ($next->start_date->gt($current->end_date)) {
                    continue;
                }
                $days = $next->duration() - 1;
                $start = $current->end_date->copy()->addDay();
                $next->update(['start_date' => $start->toDateString(), 'end_date' => $start->copy()->addDays($days)->toDateString()]);
                $queue[] = $next;
            }
        }
    }
}
