<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Tasks\Models\Task;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->user = User::create(['name' => 'Residente', 'email' => 'residente@example.com', 'password' => 'secret']);
    $this->user->projects()->attach($this->project);

    $today = Carbon::today('America/Bogota');
    $task = fn (string $title, string $status, ?Carbon $end) => Task::create([
        'project_id' => $this->project->id,
        'title' => $title,
        'priority' => 'P1',
        'status' => $status,
        'requested_by_id' => $this->user->id,
        'responsible_id' => $this->user->id,
        'start_date' => $today->copy()->subDays(10)->toDateString(),
        'scheduled_end_date' => $end?->toDateString(),
    ]);

    $task('Vencida por hacer', 'Por hacer', $today->copy()->subDays(3));
    $task('Vencida en progreso', 'En progreso', $today->copy()->subDay());
    $task('Vence hoy', 'Por hacer', $today->copy());
    $task('Futura', 'En espera', $today->copy()->addDays(5));
    $task('Completada atrasada', 'Completada', $today->copy()->subDays(5));
    $task('Sin fecha', 'Por hacer', null);
});

it('filtra solo las tareas abiertas cuya fecha de fin ya pasó', function () {
    $response = $this->actingAs($this->user)
        ->withHeader('X-Project-Id', (string) $this->project->id)
        ->getJson('/api/v1/tasks?paginate=true&overdue=true')
        ->assertOk();

    $titles = collect($response->json('data.pagination.data') ?? $response->json('pagination.data'))->pluck('title')->sort()->values()->all();
    expect($titles)->toBe(['Vencida en progreso', 'Vencida por hacer']);
});

it('reporta el conteo de vencidas en las estadísticas y lo combina con el estado', function () {
    $response = $this->actingAs($this->user)
        ->withHeader('X-Project-Id', (string) $this->project->id)
        ->getJson('/api/v1/tasks?paginate=true&overdue=true&status=En progreso')
        ->assertOk();

    $stats = $response->json('data.stats') ?? $response->json('stats');
    expect($stats['overdue'])->toBe(2)->and($stats['total'])->toBe(6);

    $titles = collect($response->json('data.pagination.data') ?? $response->json('pagination.data'))->pluck('title')->all();
    expect($titles)->toBe(['Vencida en progreso']);
});
