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

it('crea, edita y elimina pilas y no deja duplicar el código', function () {
    loadTorre3();
    $base = '/api/v1/pilas';

    $id = $this->actingAs($this->admin)->postJson("{$base}/towers/{$this->tower->id}/pilas", [
        'code' => 'z1', 'x' => 10, 'y' => 5, 'shaft_d' => 1, 'bell_d' => 1.4, 'type' => 'CT2',
    ])->assertCreated()->assertJsonPath('data.code', 'Z1')->assertJsonPath('data.target_depth', 19.5)->json('data.id');

    $this->actingAs($this->admin)->postJson("{$base}/towers/{$this->tower->id}/pilas", [
        'code' => 'A2', 'x' => 1, 'y' => 1, 'shaft_d' => 1,
    ])->assertUnprocessable()->assertJsonValidationErrors('code');

    $this->actingAs($this->admin)->putJson("{$base}/piles/{$id}", ['code' => 'Z2', 'name' => 'Pila de prueba', 'x' => 12])
        ->assertOk()->assertJsonPath('data.code', 'Z2')->assertJsonPath('data.name', 'Pila de prueba')->assertJsonPath('data.x', 12);

    $this->actingAs($this->admin)->deleteJson("{$base}/piles/{$id}")->assertOk();

    // Con avance registrado no se puede eliminar
    $a5 = pileCode('A5');
    $this->actingAs($this->admin)->postJson("{$base}/piles/{$a5->id}/avances", ['date' => now()->toDateString(), 'mode' => 'final', 'value' => 1])->assertCreated();
    $this->actingAs($this->admin)->deleteJson("{$base}/piles/{$a5->id}")->assertUnprocessable();
});

it('copia la geometría a otra torre, edita ejes y limpia la geometría sin avance', function () {
    loadTorre3();
    $base = '/api/v1/pilas';
    $torre4 = Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 4']);

    $this->actingAs($this->admin)->postJson("{$base}/towers/{$torre4->id}/copiar", ['source_tower_id' => $this->tower->id])->assertCreated();
    $this->actingAs($this->admin)->getJson("{$base}/towers/{$torre4->id}")
        ->assertJsonPath('data.kpis.total', 74)->assertJsonCount(18, 'data.layout.axes_x')->assertJsonCount(4, 'data.strata');

    // La copia no se puede repetir sobre una torre con pilas
    $this->actingAs($this->admin)->postJson("{$base}/towers/{$torre4->id}/copiar", ['source_tower_id' => $this->tower->id])->assertUnprocessable();

    $this->actingAs($this->admin)->putJson("{$base}/towers/{$torre4->id}/ejes", [
        'axes_x' => [['name' => 'B', 'pos' => 5], ['name' => 'A', 'pos' => 0]],
        'axes_y' => [['name' => '1', 'pos' => 0], ['name' => '2', 'pos' => 6.5]],
    ])->assertOk()->assertJsonPath('data.axes_x.0.name', 'A')->assertJsonPath('data.axes_x.0.dim', '5.00');

    $this->actingAs($this->admin)->deleteJson("{$base}/towers/{$torre4->id}/geometria")->assertOk();
    expect(Pile::where('tower_id', $torre4->id)->count())->toBe(0);

    // La versión cambia cuando se registra algo
    $v1 = $this->actingAs($this->admin)->getJson("{$base}/towers/{$this->tower->id}/version")->json('data.version');
    $a5 = pileCode('A5');
    $this->actingAs($this->admin)->postJson("{$base}/piles/{$a5->id}/avances", ['date' => now()->toDateString(), 'mode' => 'final', 'value' => 1]);
    $v2 = $this->actingAs($this->admin)->getJson("{$base}/towers/{$this->tower->id}/version")->json('data.version');
    expect($v2)->not->toBe($v1);

    // Con avance, la geometría de la Torre 3 no se puede borrar
    $this->actingAs($this->admin)->deleteJson("{$base}/towers/{$this->tower->id}/geometria")->assertUnprocessable();
});

it('deja en el historial quién hizo qué en cada pila y en la torre', function () {
    loadTorre3();
    $base = '/api/v1/pilas';
    $pile = pileCode('A5');

    $this->actingAs($this->admin)->postJson("{$base}/piles/{$pile->id}/avances", ['date' => now()->toDateString(), 'mode' => 'final', 'value' => 2.5])->assertCreated();
    $this->actingAs($this->admin)->putJson("{$base}/piles/{$pile->id}", ['type' => 'CT9', 'shaft_d' => 1.1])->assertOk();

    $history = $this->actingAs($this->viewer)->getJson("{$base}/piles/{$pile->id}/historial")->assertOk();
    $history->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.action', 'updated')
        ->assertJsonPath('data.0.user', 'Director')
        ->assertJsonPath('data.0.changes.0.label', 'Tipo')
        ->assertJsonPath('data.0.changes.0.new', 'CT9')
        ->assertJsonPath('data.1.action', 'progress_added');

    // La torre reúne la carga de la plantilla y lo de todas sus pilas
    $this->actingAs($this->admin)->getJson("{$base}/towers/{$this->tower->id}/historial")
        ->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('data.2.action', 'geometry_loaded');

    // Filtro por texto
    $this->actingAs($this->admin)->getJson("{$base}/towers/{$this->tower->id}/historial?search=plantilla")->assertJsonPath('meta.total', 1);

    // Proyecto: incluye pilas y la creación de la torre
    Permission::findOrCreate('proyectos.ver', 'web');
    $this->admin->givePermissionTo('proyectos.ver');
    $this->actingAs($this->admin)->getJson("/api/v1/configuracion/projects/{$this->project->id}/historial")
        ->assertOk()->assertJsonPath('meta.total', 5);
});

it('administra el catálogo de materiales y desactiva en lugar de borrar los ya usados', function () {
    $created = $this->actingAs($this->admin)->postJson('/api/v1/pilas/materiales', ['name' => 'Conglomerado', 'color' => '#334455'])
        ->assertCreated()->json('data');

    $this->actingAs($this->admin)->postJson('/api/v1/pilas/materiales', ['name' => 'conglomerado'])->assertUnprocessable();
    $this->actingAs($this->viewer)->postJson('/api/v1/pilas/materiales', ['name' => 'Otro'])->assertForbidden();

    $this->actingAs($this->admin)->putJson("/api/v1/pilas/materiales/{$created['id']}", ['name' => 'Conglomerado duro'])
        ->assertOk()->assertJsonPath('data.name', 'Conglomerado duro');

    loadTorre3();
    $pile = pileCode('A5');
    $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
        'date' => now()->toDateString(), 'mode' => 'final', 'value' => 1.5, 'material_id' => $created['id'],
    ])->assertCreated();

    $this->actingAs($this->admin)->deleteJson("/api/v1/pilas/materiales/{$created['id']}")->assertOk();
    $this->assertDatabaseHas('pile_materials', ['id' => $created['id'], 'is_active' => false]);

    $active = $this->actingAs($this->viewer)->getJson('/api/v1/pilas/materiales?active=1')->assertOk()->json('data');
    expect(collect($active)->pluck('id'))->not->toContain($created['id']);
});

it('registra material, desembombe, minería y exige soporte cuando hubo mochos', function () {
    \Illuminate\Support\Facades\Storage::fake('public');
    loadTorre3();
    $pile = pileCode('A5');
    $roca = \App\Http\Modules\Pilas\Models\PileMaterial::where('name', 'Roca')->firstOrFail();
    $url = "/api/v1/pilas/piles/{$pile->id}/avances";

    // Con mochos y sin soporte no se acepta
    $this->actingAs($this->admin)->post($url, [
        'date' => now()->toDateString(), 'mode' => 'final', 'value' => 2, 'material_id' => $roca->id, 'mochos' => '1',
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('support');

    $response = $this->actingAs($this->admin)->post($url, [
        'date' => now()->toDateString(), 'mode' => 'final', 'value' => 2, 'material_id' => $roca->id,
        'stone_removal' => '3.5', 'mining_inches' => '12', 'mochos' => '1',
        'support' => \Illuminate\Http\UploadedFile::fake()->create('acta-mochos.pdf', 50, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.logs.0.material.name', 'Roca')
        ->assertJsonPath('data.logs.0.stone_removal', 3.5)
        ->assertJsonPath('data.logs.0.mining_inches', 12)
        ->assertJsonPath('data.logs.0.mochos', true)
        ->assertJsonPath('data.logs.0.support_name', 'acta-mochos.pdf')
        ->assertJsonPath('data.logs.0.advance', 2);

    $log = \App\Http\Modules\Pilas\Models\PileProgressLog::firstOrFail();
    \Illuminate\Support\Facades\Storage::disk('public')->assertExists($log->support_path);

    // Al corregir a "sin mochos" se quita el soporte
    $this->actingAs($this->admin)->post("/api/v1/pilas/avances/{$log->id}", ['mochos' => '0'], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.logs.0.mochos', false)->assertJsonPath('data.logs.0.support_url', null);
    \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($log->support_path);
});

it('exporta el seguimiento a Excel y CSV', function () {
    loadTorre3();
    $pile = pileCode('A5');
    $this->actingAs($this->admin)->postJson("/api/v1/pilas/piles/{$pile->id}/avances", [
        'date' => now()->toDateString(), 'mode' => 'final', 'value' => 1.5, 'notes' => '=1+1',
    ])->assertCreated();

    $url = '/api/v1/pilas/towers/' . $this->tower->id . '/exportar';
    $file = tempnam(sys_get_temp_dir(), 'pilas');
    file_put_contents($file, $this->get($url)->assertOk()->streamedContent());
    $book = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($file);
    unlink($file);
    expect($book->getSheetNames())->toBe(['Seguimiento', 'Avances diarios', 'Vaciados'])
        ->and($book->getSheet(0)->getHighestDataRow())->toBe(77)
        ->and($book->getSheet(1)->getCell('D4')->getValue())->toEqual(1.5)
        ->and($book->getSheet(1)->getCell('J4')->getValue())->toBe('=1+1')
        ->and($book->getSheet(1)->getCell('J4')->getDataType())->toBe('s');

    $csv = $this->get("{$url}?format=csv")->assertOk()->streamedContent();
    expect(substr_count($csv, "\n"))->toBe(75)->and($csv)->toContain(';1,5;');
});
