<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['pilas.ver', 'pilas.registrar', 'pilas.vaciado', 'pilas.parametrizar'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->other = Project::create(['code' => 'caona', 'name' => 'Caona', 'is_active' => true]);
    $this->tower = Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 3']);

    $this->admin = User::create(['name' => 'Director', 'email' => 'director@example.com', 'password' => 'secret']);
    $this->admin->givePermissionTo(['pilas.ver', 'pilas.registrar', 'pilas.vaciado', 'pilas.parametrizar']);
    $this->admin->projects()->attach($this->project);

    $this->viewer = User::create(['name' => 'Visitante', 'email' => 'visitante@example.com', 'password' => 'secret']);
    $this->viewer->givePermissionTo(['pilas.ver']);
    $this->viewer->projects()->attach($this->project);
});

function loadTorre3(): void
{
    test()->actingAs(test()->admin)
        ->postJson('/api/v1/pilas/towers/' . test()->tower->id . '/plantilla', ['template' => 'san_miguel_torre3'])
        ->assertCreated();
}

function pileCode(string $code): Pile
{
    return Pile::where('tower_id', test()->tower->id)->where('code', $code)->firstOrFail();
}

it('carga la geometría de la Torre 3 con sus 74 pilas, ejes y estratos', function () {
    loadTorre3();

    $response = $this->actingAs($this->admin)->getJson('/api/v1/pilas/towers/' . $this->tower->id)->assertOk();

    $response->assertJsonPath('data.kpis.total', 74)
        ->assertJsonCount(74, 'data.piles')
        ->assertJsonCount(18, 'data.layout.axes_x')
        ->assertJsonCount(6, 'data.layout.axes_y')
        ->assertJsonCount(4, 'data.strata')
        ->assertJsonPath('data.kpis.by_status.pending', 74);

    // No se puede cargar dos veces
    $this->actingAs($this->admin)
        ->postJson('/api/v1/pilas/towers/' . $this->tower->id . '/plantilla', ['template' => 'san_miguel_torre3'])
        ->assertUnprocessable();
});

it('registra avance por cota y por metros y calcula estado, rendimiento y avance neto', function () {
    loadTorre3();
    $pile = pileCode('A5');

    $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
        'date' => now()->subDay()->toDateString(), 'mode' => 'final', 'value' => 1.0,
    ])->assertCreated();

    $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
        'date' => now()->toDateString(), 'mode' => 'delta', 'value' => 1.2, 'notes' => 'Arcilla firme',
    ])->assertCreated()
        ->assertJsonPath('data.current_depth', 2.2)
        ->assertJsonPath('data.status', 'digging')
        ->assertJsonPath('data.working_days', 2)
        ->assertJsonPath('data.avg_m_per_day', 1.1)
        ->assertJsonPath('data.today_advance', 1.2)
        ->assertJsonPath('data.logs.1.depth_start', 1)
        ->assertJsonPath('data.logs.1.advance', 1.2);

    // Una cota menor a la actual no se acepta
    $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
        'date' => now()->toDateString(), 'mode' => 'final', 'value' => 2.0,
    ])->assertUnprocessable();
});

it('pasa a campana, excavada y vaciada, y no permite vaciar antes de la cota de diseño', function () {
    loadTorre3();
    $pile = pileCode('P4');
    $post = fn ($value) => $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
        'date' => now()->toDateString(), 'mode' => 'final', 'value' => $value,
    ]);

    $post(18.2)->assertJsonPath('data.status', 'campana');

    $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/vaciado", [
        'date' => now()->toDateString(), 'actual_volume' => 17.2,
    ])->assertUnprocessable();

    $post(19.5)->assertJsonPath('data.status', 'done');

    $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/vaciado", [
        'date' => now()->toDateString(), 'actual_volume' => 17.2, 'fc' => '4000 psi', 'remision' => '88342', 'supplier' => 'Argos',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'poured')
        ->assertJsonPath('data.pour.supplier', 'Argos')
        ->assertJsonPath('data.progress_pct', 100);

    expect($pile->fresh()->pour->theoretical_volume)->toBeGreaterThan(14);

    // Vaciada: no admite más avance hasta eliminar el vaciado
    $post(19.8)->assertUnprocessable();
    $this->actingAs($this->admin)->deleteJson("/api/v1/pilas/piles/{$pile->id}/vaciado")
        ->assertOk()->assertJsonPath('data.status', 'done');
});

it('corrige y elimina registros recalculando el avance', function () {
    loadTorre3();
    $pile = pileCode('M5');
    foreach ([[3, 2.0], [2, 4.2], [1, 6.0]] as [$daysAgo, $depth]) {
        $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
            'date' => now()->subDays($daysAgo)->toDateString(), 'mode' => 'final', 'value' => $depth,
        ])->assertCreated();
    }
    $logs = $pile->fresh()->logs;

    $this->actingAs($this->admin)->putJson("/api/v1/pilas/avances/{$logs[1]->id}", ['depth_end' => 4.5])
        ->assertOk()->assertJsonPath('data.logs.2.advance', 1.5);

    // Una corrección que deja un día con avance negativo se rechaza
    $this->actingAs($this->admin)->putJson("/api/v1/pilas/avances/{$logs[1]->id}", ['depth_end' => 7])
        ->assertUnprocessable();

    $this->actingAs($this->admin)->deleteJson("/api/v1/pilas/avances/{$logs[2]->id}")
        ->assertOk()->assertJsonPath('data.current_depth', 4.5);
});

it('registra la planilla de fin de jornada de varias pilas', function () {
    loadTorre3();
    $entries = collect(['Q6' => 1.5, 'J4' => 3.0])->map(fn ($d, $code) => ['pile_id' => pileCode($code)->id, 'depth_end' => $d])->values();

    $this->actingAs($this->admin)->postJson('/api/v1/pilas/towers/' . $this->tower->id . '/avances', [
        'date' => now()->toDateString(), 'entries' => $entries,
    ])->assertCreated();

    $this->actingAs($this->admin)->getJson('/api/v1/pilas/towers/' . $this->tower->id)
        ->assertJsonPath('data.kpis.today_meters', 4.5)
        ->assertJsonPath('data.kpis.active', 2);
});

it('parametriza profundidades por pila, para toda la torre y el perfil geotécnico', function () {
    loadTorre3();
    $pile = pileCode('C4');

    $this->actingAs($this->admin)->putJson("/api/v1/pilas/piles/{$pile->id}", ['target_depth' => 21, 'bell_start_depth' => 19.2])
        ->assertOk()->assertJsonPath('data.target_depth', 21);

    $this->actingAs($this->admin)->putJson('/api/v1/pilas/towers/' . $this->tower->id . '/profundidades', ['target_depth' => 20, 'bell_start_depth' => 18.5])
        ->assertOk();
    expect(Pile::where('tower_id', $this->tower->id)->where('target_depth', 20)->count())->toBe(74);

    $this->actingAs($this->admin)->putJson('/api/v1/pilas/towers/' . $this->tower->id . '/estratos', ['strata' => [
        ['name' => 'Relleno', 'depth_start' => 0, 'depth_end' => 1.5, 'color' => '#a16207', 'pattern' => 'clay'],
        ['name' => 'Roca', 'depth_start' => 1.5, 'depth_end' => 20, 'pattern' => 'rock'],
    ]])->assertOk()->assertJsonCount(2, 'data');
});

it('respeta permisos y el acceso al proyecto', function () {
    loadTorre3();
    $pile = pileCode('A5');

    // Solo lectura
    $this->actingAs($this->viewer)->getJson('/api/v1/pilas/towers/' . $this->tower->id)->assertOk();
    $this->actingAs($this->viewer)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
        'date' => now()->toDateString(), 'mode' => 'final', 'value' => 1,
    ])->assertForbidden();

    // Torre de un proyecto al que no tiene acceso
    $foreign = Tower::create(['project_id' => $this->other->id, 'name' => 'TORRE 1']);
    $this->actingAs($this->admin)->getJson('/api/v1/pilas/towers/' . $foreign->id)->assertForbidden();

    // El listado de torres solo trae las del proyecto activo
    $this->actingAs($this->admin)->withHeader('X-Project-Id', (string) $this->project->id)
        ->getJson('/api/v1/pilas/towers')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.piles_count', 74);
});
