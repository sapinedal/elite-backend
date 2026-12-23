<?php

namespace App\Http\Modules\Obra\Models;

use App\Http\Modules\Auditoria\Concerns\Auditable;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Tasks\Models\Task;
use App\Http\Modules\Users\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/** Actividad o hito de la programación de obra de un centro de costos. */
class ScheduleActivity extends Model
{
    use Auditable;

    public const TYPE_ACTIVITY = 'activity';
    public const TYPE_MILESTONE = 'milestone';

    protected $fillable = ['tower_id', 'name', 'chapter', 'type', 'start_date', 'end_date', 'responsible_id', 'progress', 'notes'];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'progress' => 'integer',
    ];

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }

    public function responsible()
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /** Tareas del Kanban que ejecutan esta actividad. */
    public function tasks()
    {
        return $this->hasMany(Task::class, 'schedule_activity_id')->orderBy('id');
    }

    public function predecessors()
    {
        return $this->belongsToMany(self::class, 'schedule_dependencies', 'activity_id', 'predecessor_id');
    }

    public function successors()
    {
        return $this->belongsToMany(self::class, 'schedule_dependencies', 'predecessor_id', 'activity_id');
    }

    public function isMilestone(): bool
    {
        return $this->type === self::TYPE_MILESTONE;
    }

    /** Duración en días calendario, contando el primero y el último. */
    public function duration(): int
    {
        return (int) $this->start_date->diffInDays($this->end_date) + 1;
    }

    /** Avance ejecutado: promedio de las tareas vinculadas o, si no tiene, el registrado a mano. */
    public function executed(): float
    {
        return $this->tasks->isEmpty()
            ? (float) $this->progress
            : round($this->tasks->avg(fn (Task $t) => $t->effectiveProgress()), 1);
    }

    /** Avance que debería llevar en la fecha, repartido por igual entre sus días. */
    public function planned(CarbonInterface $date): float
    {
        $day = $date->toDateString();
        if ($day < $this->start_date->toDateString()) {
            return 0;
        }
        if ($day >= $this->end_date->toDateString()) {
            return 100;
        }

        return round(($this->start_date->diffInDays($day) + 1) / $this->duration() * 100, 1);
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'programacion'; }

    public function auditNoun(): string { return $this->isMilestone() ? 'el hito' : 'la actividad'; }

    public function auditLabel(): string { return (string) $this->name; }

    public function auditFieldLabels(): array
    {
        return [
            'name' => 'Nombre', 'chapter' => 'Capítulo', 'type' => 'Tipo', 'start_date' => 'Inicio', 'end_date' => 'Fin',
            'responsible_id' => 'Responsable', 'progress' => 'Avance (%)', 'notes' => 'Notas',
        ];
    }

    public function auditFormat(string $field, mixed $value): ?string
    {
        return match (true) {
            $field === 'responsible_id' && $value => User::withTrashed()->find($value)?->name,
            $field === 'type' => $value === self::TYPE_MILESTONE ? 'Hito' : 'Actividad',
            default => null,
        };
    }

    public function auditContext(): array
    {
        return ['project_id' => $this->tower?->project_id, 'tower_id' => $this->tower_id];
    }
}
