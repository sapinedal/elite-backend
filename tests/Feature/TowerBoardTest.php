<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Documental\Models\ProjectDocumentLink;
use App\Http\Modules\Obra\Models\CostComparison;
use App\Http\Modules\Obra\Models\RoadmapItem;
use App\Http\Modules\Obra\Models\ScheduleActivity;
use App\Http\Modules\Obra\Models\SiteLog;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Pilas\Models\PilePour;
use App\Http\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['documental.cache_store' => 'array']);
    Storage::fake('s3');
    foreach (['tablero.ver', 'tablero.editar', 'comparativo_gerencia.ver', 'contratacion.ver', 'documental.ver'] as $p) {
        Permission::findOrCreate($p, 'web');
    }
    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->tower = Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 3']);
    $this->manager = User::create(['name' => 'Gerente', 'email' => 'gerente@example.com', 'password' => 'secret']);
    $this->manager->givePermissionTo(['tablero.ver', 'tablero.editar', 'comparativo_gerencia.ver', 'contratacion.ver', 'documental.ver']);
    $this->resident = User::create(['name' => 'Residente', 'email' => 'residente@example.com', 'password' => 'secret']);
    $this->resident->givePermissionTo(['tablero.ver', 'tablero.editar']);
    $this->manager->projects()->attach($this->project);
    $this->resident->projects()->attach($this->project);
    $this->withHeader('X-Project-Id', (string) $this->project->id);
    $this->url = "/api/v1/tablero/towers/{$this->tower->id}";
    $this->today = now('America/Bogota');
});

function indicator(array $data, string $key): array
{
    return collect($data['indicators'])->firstWhere('key', $key);
}

it('sin información muestra los doce indicadores en «sin dato»', function () {
    $data = $this->actingAs($this->manager)->getJson($this->url)->assertOk()->json('data');
    expect($data['indicators'])->toHaveCount(12)
        ->and(array_unique(array_column($data['indicators'], 'status')))->toBe(['sin_dato'])
        ->and($data['alerts'])->toBe([])->and($data['budget']['value'])->toBeNull();
});

it('reúne programación, pilas, bitácora, pólizas, actas y comparativo de la torre', function () {
    $activity = fn (array $d) => ScheduleActivity::create($d + ['tower_id' => $this->tower->id, 'type' => 'activity', 'progress' => 0]);
    $day = fn (int $n) => $this->today->copy()->addDays($n)->toDateString();
    $activity(['name' => 'Excavación', 'chapter' => 'Fundaciones', 'start_date' => $day(-9), 'end_date' => $day(0), 'progress' => 40]);
    $activity(['name' => 'Acero', 'start_date' => $day(-1), 'end_date' => $day(8)]);
    $activity(['name' => 'Placa', 'start_date' => $day(20), 'end_date' => $day(30)]);
    $activity(['name' => 'Fin de cimentación', 'type' => 'milestone', 'start_date' => $day(5), 'end_date' => $day(5)]);
    $pile = Pile::create(['tower_id' => $this->tower->id, 'code' => 'A1', 'target_depth' => 20, 'current_depth' => 20, 'status' => Pile::STATUS_POURED]);
    Pile::create(['tower_id' => $this->tower->id, 'code' => 'A2', 'target_depth' => 20, 'current_depth' => 0]);
    PilePour::create(['pile_id' => $pile->id, 'date' => $day(0), 'theoretical_volume' => 10, 'actual_volume' => 11.2]);
    SiteLog::create(['tower_id' => $this->tower->id, 'date' => $day(-6), 'activities' => 'x', 'news' => 'Llegó la piloteadora', 'user_id' => $this->manager->id]);
    $contract = DB::table('contratacion_contracts')->insertGetId(['project_id' => $this->project->id, 'tower_id' => $this->tower->id, 'contract_code' => 'C', 'consecutive' => '1', 'contractor_name' => 'Pilotes SAS', 'object' => 'Pilas', 'status' => 'En ejecución']);
    DB::table('contratacion_policies')->insert(['contract_id' => $contract, 'policy_type' => 'Cumplimiento', 'expires_at' => $day(-3)]);
    Storage::disk('s3')->put('tecnica/ACTAS/Acta 1.pdf', 'x');
    ProjectDocumentLink::create(['project_id' => $this->project->id, 'module' => 'actas_comite', 'label' => 'Actas', 'kind' => 'folder', 'target' => 'tecnica/ACTAS']);
    $row = ['ideal' => .2, 'labor' => 0, 'supplies' => 0, 'all_in' => 0, 'share' => .8, 'difference' => .6, 'difference_value' => 5, 'reference' => 0];
    CostComparison::create(['tower_id' => $this->tower->id, 'period' => '2026-12-01', 'source_path' => 'tecnica/V2.xlsm', 'data' => [
        'rows' => [['name' => 'Estructura', 'total' => 800, 'status' => 'Por encima del ideal'] + $row, ['name' => 'Aseo', 'total' => 200, 'status' => 'En rango'] + $row],
        'total' => ['name' => 'TOTAL', 'total' => 1000, 'status' => ''] + $row,
    ]]);
    $this->actingAs($this->manager)->putJson("{$this->url}/datos", ['budget' => ['supplies' => 120], 'indicators' => [
        'concreto' => ['target' => 5, 'limit' => 15], 'acero' => ['value' => 9, 'target' => 3, 'limit' => 5], 'cilindros' => ['value' => 98, 'target' => 95], 'pilas' => ['target' => 40],
    ]])->assertOk();

    $data = $this->getJson($this->url)->assertOk()->json('data');
    expect($data['budget'])->toMatchArray(['value' => 1000, 'contracts' => 1, 'supplies' => 120, 'chapters' => 2, 'version' => 'V2.xlsm'])
        ->and(array_map(fn ($g) => $g['count'], $data['activities']))->toBe(['en_ejecucion' => 1, 'pendientes' => 1, 'no_iniciadas' => 1])
        ->and($data['milestones'][0]['name'])->toBe('Fin de cimentación')
        ->and($data['news'][0]['news'])->toBe('Llegó la piloteadora')
        ->and(indicator($data, 'avance')['status'])->toBe('fuera')
        ->and(indicator($data, 'concreto'))->toMatchArray(['value' => 12, 'status' => 'atencion'])
        ->and(indicator($data, 'acero')['status'])->toBe('fuera')
        ->and(indicator($data, 'cilindros')['status'])->toBe('en_meta')
        ->and(indicator($data, 'pilas'))->toMatchArray(['value' => 50, 'status' => 'en_meta'])
        ->and(indicator($data, 'actas'))->toMatchArray(['value' => 1, 'status' => 'en_meta', 'detail' => 'Última: hoy'])
        ->and(indicator($data, 'vencimientos')['status'])->toBe('fuera')
        ->and(indicator($data, 'croma')['status'])->toBe('sin_dato')
        ->and(array_column($data['alerts'], 'type'))->toBe(['poliza', 'programacion', 'programacion', 'presupuesto', 'bitacora']);
});

it('no muestra costos ni pólizas sin permiso, y al guardar no los borra', function () {
    $this->actingAs($this->manager)->putJson("{$this->url}/datos", ['budget' => ['value' => 500], 'indicators' => ['costo' => ['value' => 40, 'target' => 50]]])->assertOk();

    $data = $this->actingAs($this->resident)->putJson("{$this->url}/datos", ['budget' => ['value' => 1], 'indicators' => ['costo' => ['value' => 1], 'acero' => ['value' => 2, 'target' => 3]]])->assertOk()->json('data');
    expect($data['budget'])->toBeNull()->and($data['settings']['budget'])->toBeNull()->and($data['settings']['indicators'])->not->toHaveKey('costo')
        ->and(indicator($data, 'costo'))->toMatchArray(['value' => null, 'status' => 'sin_dato'])
        ->and(indicator($data, 'vencimientos')['value'])->toBeNull();

    $data = $this->actingAs($this->manager)->getJson($this->url)->json('data');
    expect($data['budget']['value'])->toBe(500)->and(indicator($data, 'costo'))->toMatchArray(['value' => 40, 'status' => 'en_meta'])->and(indicator($data, 'acero')['status'])->toBe('en_meta');
});

it('administra memorias y ruta al 100 %, y respeta proyecto y permisos', function () {
    Storage::disk('s3')->put('tecnica/memoria.xlsx', 'x');
    $this->actingAs($this->manager)->postJson("{$this->url}/memorias", ['name' => 'Acero', 'path' => 'tecnica/no.xlsx', 'status' => 'conforme'])->assertUnprocessable();
    $data = $this->postJson("{$this->url}/memorias", ['name' => 'Acero', 'path' => 'tecnica/memoria.xlsx', 'status' => 'por_confirmar'])->assertOk()->json('data');
    expect($data['memories'])->toHaveCount(1)->and($data['alerts'][0]['text'])->toBe('1 memoria de cantidades por confirmar');
    // Sin acceso al repositorio no se ven
    $this->actingAs($this->resident)->getJson($this->url)->assertJsonCount(0, 'data.memories');

    $id = $this->postJson("{$this->url}/ruta", ['title' => 'Cargar programación', 'status' => 'en_curso'])->assertOk()->json('data.0.id');
    $this->putJson("/api/v1/tablero/ruta/{$id}", ['title' => 'Cargar programación', 'status' => 'listo'])->assertJsonPath('data.0.status', 'listo');

    $other = User::create(['name' => 'Otro', 'email' => 'otro@example.com', 'password' => 'secret']);
    $other->givePermissionTo('tablero.ver', 'tablero.editar');
    $this->withHeader('X-Project-Id', '')->actingAs($other)->getJson($this->url)->assertForbidden();
    $this->deleteJson("/api/v1/tablero/ruta/{$id}")->assertForbidden();
    $other->revokePermissionTo('tablero.editar');
    expect(RoadmapItem::count())->toBe(1);

    $this->withHeader('X-Project-Id', (string) $this->project->id);
    $this->resident->revokePermissionTo('tablero.editar');
    $this->actingAs($this->resident->fresh())->putJson("{$this->url}/datos", ['indicators' => []])->assertForbidden();
});

it('rechaza un límite de atención que no va después de la meta', function () {
    $this->actingAs($this->manager)->putJson("{$this->url}/datos", ['indicators' => ['acero' => ['value' => 4, 'target' => 5, 'limit' => 3]]])->assertUnprocessable();
    $this->putJson("{$this->url}/datos", ['indicators' => ['cilindros' => ['value' => 90, 'target' => 95, 'limit' => 85]]])->assertOk();
});
