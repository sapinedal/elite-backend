<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\ScheduleActivity;
use App\Http\Modules\Tasks\Models\Task;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 15:00:00');
    foreach (['programacion.ver', 'programacion.editar'] as $p) {
        Permission::findOrCreate($p, 'web');
    }
    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->other = Project::create(['code' => 'caona', 'name' => 'Caona', 'is_active' => true]);
    $this->tower = Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 3']);
    $this->user = User::create(['name' => 'Director', 'email' => 'director@example.com', 'password' => 'secret']);
    $this->user->givePermissionTo(['programacion.ver', 'programacion.editar']);
    $this->user->projects()->attach([$this->project->id, $this->other->id]);
    $this->actingAs($this->user);
    $this->url = "/api/v1/programacion/towers/{$this->tower->id}";
});

afterEach(fn () => Carbon::setTestNow());

function activityData(array $extra = []): array
{
    return ['name' => 'Excavación', 'chapter' => 'Fundaciones', 'type' => 'activity', 'start_date' => '2026-12-01', 'end_date' => '2026-12-20',
        'predecessor_ids' => [], 'task_ids' => [], ...$extra];
}

function newActivity(array $extra = []): ScheduleActivity
{
    test()->postJson(test()->url, activityData($extra))->assertCreated();

    return ScheduleActivity::latest('id')->first();
}

it('compara lo programado con lo ejecutado y pondera por duración', function () {
    newActivity(['progress' => 20]); // 20 días, lleva 10: 50 % programado
    newActivity(['name' => 'Localización', 'start_date' => '2026-12-01', 'end_date' => '2026-12-05', 'progress' => 100]);
    newActivity(['name' => 'Entrega', 'type' => 'milestone', 'start_date' => '2026-12-28', 'end_date' => null]);

    $this->getJson($this->url)->assertOk()
        ->assertJsonPath('data.summary.planned', 60)
        ->assertJsonPath('data.summary.progress', 36)
        ->assertJsonPath('data.summary.status', 'atrasada')
        ->assertJsonPath('data.summary.by_status.completada', 1)
        ->assertJsonCount(1, 'data.summary.today_ids')
        ->assertJsonPath('data.summary.next_milestones.0.name', 'Entrega');
});

it('refleja el avance de las tareas del Kanban en la actividad', function () {
    $activity = newActivity(['create_task' => true, 'progress' => 90]);
    $task = Task::firstOrFail();
    expect($task->schedule_activity_id)->toBe($activity->id)->and($task->scheduled_end_date->toDateString())->toBe('2026-12-20');
    $second = Task::create(['project_id' => $this->project->id, 'title' => 'Retiro', 'priority' => 'P2', 'status' => 'Por hacer', 'requested_by_id' => $this->user->id]);
    $this->putJson("/api/v1/programacion/actividades/{$activity->id}", activityData(['task_ids' => [$task->id, $second->id]]))->assertOk()
        ->assertJsonPath('data.activities.0.progress', 0);

    $this->putJson("/api/v1/tasks/{$task->id}", ['progress' => 40])->assertOk()->assertJsonPath('task.schedule_activity.name', 'Excavación');
    $this->getJson($this->url)->assertJsonPath('data.activities.0.progress', 20);
    $this->putJson("/api/v1/tasks/{$second->id}", ['status' => 'Completada'])->assertOk();
    $this->getJson($this->url)->assertJsonPath('data.activities.0.progress', 70);

    // Una tarea vinculada no se puede tomar desde otra actividad
    $this->postJson($this->url, activityData(['name' => 'Otra', 'task_ids' => [$task->id]]))->assertUnprocessable();
    expect(ScheduleActivity::count())->toBe(1);

    // Al mover la tarea de proyecto se desvincula; al eliminar la actividad, las tareas quedan
    $this->putJson("/api/v1/tasks/{$second->id}", ['project_id' => $this->other->id])->assertOk();
    expect($second->fresh()->schedule_activity_id)->toBeNull();
    $this->deleteJson("/api/v1/programacion/actividades/{$activity->id}")->assertOk();
    expect($task->fresh()->schedule_activity_id)->toBeNull();
});

it('valida ciclos, avisa cruces y corre las sucesoras', function () {
    $a = newActivity();
    $b = newActivity(['name' => 'Acero', 'start_date' => '2026-12-21', 'end_date' => '2026-12-25', 'predecessor_ids' => [$a->id]]);
    $c = newActivity(['name' => 'Vaciado', 'start_date' => '2026-12-26', 'end_date' => '2026-12-27', 'predecessor_ids' => [$b->id]]);

    $this->putJson("/api/v1/programacion/actividades/{$a->id}", activityData(['predecessor_ids' => [$c->id]]))->assertUnprocessable();
    $this->putJson("/api/v1/programacion/actividades/{$a->id}", activityData(['predecessor_ids' => [$a->id]]))->assertUnprocessable();

    $this->putJson("/api/v1/programacion/actividades/{$a->id}", activityData(['end_date' => '2026-12-22']))->assertOk()
        ->assertJsonPath('data.activities.1.conflicts.0', 'Excavación');
    $this->putJson("/api/v1/programacion/actividades/{$a->id}", activityData(['end_date' => '2026-12-22', 'shift_successors' => true]))->assertOk();
    expect($b->fresh()->start_date->toDateString())->toBe('2026-12-23')
        ->and($b->fresh()->end_date->toDateString())->toBe('2026-12-27')
        ->and($c->fresh()->start_date->toDateString())->toBe('2026-12-28');
});

it('exporta a Excel y PDF y exige permisos', function () {
    $this->get("{$this->url}/exportar?format=pdf")->assertOk();
    newActivity(['progress' => 30]);
    newActivity(['name' => 'Entrega', 'type' => 'milestone', 'start_date' => '2027-02-10']);
    expect($this->get("{$this->url}/exportar?format=pdf")->assertOk()->getContent())->toStartWith('%PDF');
    expect($this->get("{$this->url}/exportar?format=xlsx")->assertOk()->streamedContent())->toStartWith('PK');

    $viewer = User::create(['name' => 'Ver', 'email' => 'ver@example.com', 'password' => 'secret']);
    $viewer->givePermissionTo('programacion.ver');
    $viewer->projects()->attach($this->project);
    $this->actingAs($viewer)->getJson($this->url)->assertOk();
    $this->actingAs($viewer)->postJson($this->url, activityData())->assertForbidden();
});
