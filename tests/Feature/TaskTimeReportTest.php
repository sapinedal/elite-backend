<?php

use App\Http\Modules\Configuracion\Models\Area;
use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Tasks\Models\Task;
use App\Http\Modules\Tasks\Models\TaskAuditLog;
use App\Http\Modules\Tasks\Service\TaskTimeReportService;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['bitacora.reporte_tiempos', 'bitacora.reporte_tiempos_todas', 'proyectos.ver_todos'] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->comercial = Area::create(['name' => 'Comercial']);
    $this->tecnica = Area::create(['name' => 'Técnica']);

    $this->asesora = User::create(['name' => 'Asesora', 'email' => 'asesora@example.com', 'password' => 'secret', 'area_id' => $this->comercial->id]);
    $this->asesora->projects()->attach($this->project);

    // Tarea creada el 1 dic 8:00, en progreso a las 10:00, en espera a las 13:00, en progreso 14:00, completada 16:00
    Carbon::setTestNow(Carbon::parse('2026-12-01 13:00:00', 'UTC'));
    $this->task = Task::create([
        'project_id' => $this->project->id, 'title' => 'Llamar cliente', 'priority' => 'P2', 'status' => 'Completada',
        'requested_by_id' => $this->asesora->id, 'responsible_id' => $this->asesora->id, 'area_id' => $this->comercial->id,
        'start_date' => '2026-12-01', 'scheduled_end_date' => '2026-12-02', 'actual_end_date' => '2026-12-01',
    ]);
    $log = function (string $at, string $action, array $status) {
        $l = TaskAuditLog::create(['task_id' => $this->task->id, 'user_id' => $this->asesora->id, 'action' => $action, 'changes' => ['status' => $status]]);
        $l->forceFill(['created_at' => Carbon::parse($at, 'UTC'), 'updated_at' => Carbon::parse($at, 'UTC')])->save();
    };
    $log('2026-12-01 13:00:00', 'created', ['new' => 'Por hacer']);
    $log('2026-12-01 15:00:00', 'updated', ['old' => 'Por hacer', 'new' => 'En progreso']);
    $log('2026-12-01 18:00:00', 'updated', ['old' => 'En progreso', 'new' => 'En espera']);
    $log('2026-12-01 19:00:00', 'updated', ['old' => 'En espera', 'new' => 'En progreso']);
    $log('2026-12-01 21:00:00', 'updated', ['old' => 'En progreso', 'new' => 'Completada']);

    Task::create([
        'project_id' => $this->project->id, 'title' => 'Tarea técnica', 'priority' => 'P2', 'status' => 'Por hacer',
        'requested_by_id' => $this->asesora->id, 'area_id' => $this->tecnica->id,
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
});

it('calcula las horas por estado a partir del historial', function () {
    $rows = app(TaskTimeReportService::class)->rows($this->asesora, $this->comercial->id, '2026-12-01', '2026-12-31');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['hours_todo'])->toEqual(2)
        ->and($rows[0]['hours_in_progress'])->toEqual(5)
        ->and($rows[0]['hours_waiting'])->toEqual(1)
        ->and($rows[0]['hours_total'])->toEqual(8)
        ->and($rows[0]['on_time'])->toBeTrue()
        ->and($rows[0]['real_days'])->toBe(1);
});

it('niega el reporte sin permiso', function () {
    $this->actingAs($this->asesora)
        ->getJson("/api/v1/tasks/time-report?area_id={$this->comercial->id}&from=2026-12-01&to=2026-12-31")
        ->assertForbidden();
});

it('con el permiso de su área solo descarga su área', function () {
    $this->asesora->givePermissionTo('bitacora.reporte_tiempos');

    $this->actingAs($this->asesora)->getJson('/api/v1/tasks/time-report/options')
        ->assertOk()->assertJsonPath('areas.0.name', 'Comercial')->assertJsonCount(1, 'areas');

    $this->actingAs($this->asesora)
        ->get("/api/v1/tasks/time-report?area_id={$this->comercial->id}&from=2026-12-01&to=2026-12-31")
        ->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    $this->actingAs($this->asesora)
        ->getJson("/api/v1/tasks/time-report?area_id={$this->tecnica->id}&from=2026-12-01&to=2026-12-31")
        ->assertForbidden();
});

it('con el permiso de todas las áreas descarga cualquiera', function () {
    $this->asesora->givePermissionTo('bitacora.reporte_tiempos_todas');

    $this->actingAs($this->asesora)->getJson('/api/v1/tasks/time-report/options')->assertJsonCount(2, 'areas');
    $this->actingAs($this->asesora)
        ->get("/api/v1/tasks/time-report?area_id={$this->tecnica->id}&from=2026-12-01&to=2026-12-31")
        ->assertOk();
});
