<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Documental\Models\ProjectDocumentLink;
use App\Http\Modules\Obra\Models\CostComparison;
use App\Http\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['documental.cache_store' => 'array']);
    Storage::fake('s3');
    foreach (['documental.ver', 'documental.subir', 'documental.renombrar', 'documental.eliminar', 'documental.administrar', 'comparativo_gerencia.ver', 'comparativo_gerencia.cargar', 'contratacion.ver'] as $p) {
        Permission::findOrCreate($p, 'web');
    }
    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->t2 = Tower::create(['project_id' => $this->project->id, 'name' => 'Torre 2']);
    $this->t3 = Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 3']);
    $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret']);
    $this->admin->givePermissionTo(['documental.ver', 'documental.administrar', 'comparativo_gerencia.ver', 'comparativo_gerencia.cargar']);
    $this->user = User::create(['name' => 'Residente', 'email' => 'residente@example.com', 'password' => 'secret']);
    $this->user->givePermissionTo(['documental.ver', 'documental.subir', 'documental.renombrar', 'documental.eliminar']);
    foreach ([$this->admin, $this->user] as $u) {
        $u->projects()->attach($this->project);
    }
    $this->withHeader('X-Project-Id', (string) $this->project->id);
});

function putFiles(array $paths): void
{
    foreach ($paths as $path) {
        Storage::disk('s3')->put($path, 'x');
    }
}

it('detecta las rutas aunque cambien tildes, mayúsculas o numeración, y las separa por torre', function () {
    putFiles([
        'tecnica/PLANOS/Planos definitivos/01. Arquitectónicos/Torre 3/A1.pdf',
        'tecnica/PLANOS/Planos definitivos/01. Arquitectónicos/T2/A1.pdf',
        'tecnica/PLANOS/Planos definitivos/HIDROSANITARIAS GAS URBANISMO/U1.pdf',
        'tecnica/PLANOS/Planos definitivos/TORRE 3/Redes de gas/G1.pdf',
        'tecnica/ACTAS/ACTAS DE COMITÉ/Acta 1.pdf',
        'tecnica/ACTAS/ACTAS ENTREGA APTOS A COMERCIAL T1 Y T2/a.pdf',
        'tecnica/PRESUPUESTO/V5 PRESUPUESTO Y MEMORIA DE CANTIDADES TORRE 2 (22.454 aprobado).xlsx',
        'tecnica/PRESUPUESTO/V2_PRESUPUESTO_Y_MEMORIA_DE_CANTIDADES_TORRE_3_macros_FINAL.xlsm',
        'tecnica/PRESUPUESTO/Muros de contención/Presupuesto Muro de contención M1 y M2.xlsx',
        'tecnica/PRESUPUESTO/Muros de contención/Presupuesto Muro de contención M3 y M4.xlsx',
        'tecnica/PLIEGOS DE CONDICIONES/TORRE 3/Pliego.pdf',
        'tecnica/LICENCIAS/LICENCIAS SAN MIGUEL/Cuadro de licencias San Miguel.xlsx',
        'tecnica/PÓLIZAS/Control pólizas.xlsx',
        'tecnica/ESPECIFICACIONES PROYECTO/Especificaciones apartamentos.pdf',
        'tecnica/MANUALES/Manual de tolerancias.pdf',
    ]);

    $data = $this->actingAs($this->admin)->getJson('/api/v1/documentos-proyecto/sugerencias')->assertOk()->json('data');
    $found = collect($data['suggestions'])->mapWithKeys(fn ($s) => [$s['target'] => [$s['module'], $s['label'], $s['tower_id']]]);

    expect($found['tecnica/PLANOS/Planos definitivos/01. Arquitectónicos/Torre 3'])->toBe(['planos', 'Arquitectónicos', $this->t3->id])
        ->and($found['tecnica/PLANOS/Planos definitivos/01. Arquitectónicos/T2'])->toBe(['planos', 'Arquitectónicos', $this->t2->id])
        ->and($found['tecnica/PLANOS/Planos definitivos/HIDROSANITARIAS GAS URBANISMO'][1])->toBe('Hidrosanitarias y gas urbanismo')
        ->and($found['tecnica/PLANOS/Planos definitivos/TORRE 3/Redes de gas'])->toBe(['planos', 'Redes de gas', $this->t3->id])
        ->and($found['tecnica/ACTAS/ACTAS ENTREGA APTOS A COMERCIAL T1 Y T2'])->toBe(['entregas', 'Entrega de apartamentos a comercial', null])
        ->and($found['tecnica/PRESUPUESTO/V5 PRESUPUESTO Y MEMORIA DE CANTIDADES TORRE 2 (22.454 aprobado).xlsx'])->toBe(['presupuesto', 'Presupuesto Torre 2', $this->t2->id])
        ->and($found['tecnica/PRESUPUESTO/V2_PRESUPUESTO_Y_MEMORIA_DE_CANTIDADES_TORRE_3_macros_FINAL.xlsm'][2])->toBe($this->t3->id)
        ->and($found['tecnica/PLIEGOS DE CONDICIONES/TORRE 3'])->toBe(['pliegos', 'Pliegos de condiciones', $this->t3->id])
        ->and($found['tecnica/LICENCIAS/LICENCIAS SAN MIGUEL/Cuadro de licencias San Miguel.xlsx'][1])->toBe('Cuadro de licencias')
        ->and($found['tecnica/PÓLIZAS/Control pólizas.xlsx'][0])->toBe('polizas_generales')
        ->and($found['tecnica/ESPECIFICACIONES PROYECTO/Especificaciones apartamentos.pdf'][0])->toBe('especificaciones')
        ->and($found['tecnica/MANUALES/Manual de tolerancias.pdf'][1])->toBe('Manual de tolerancias')
        ->and(collect($data['missing'])->pluck('label'))->toContain('Control presupuestal', 'Presupuesto Portería', 'Topográficos')
        ->and(collect($data['suggestions'])->where('module', 'presupuesto'))->toHaveCount(4);

    // Lo que se guarda aparece en el menú y ya no se vuelve a proponer
    $this->postJson('/api/v1/documentos-proyecto/lote', ['links' => $data['suggestions']])->assertCreated();
    $this->getJson('/api/v1/documentos-proyecto/sugerencias')->assertJsonCount(0, 'data.suggestions');
    $this->actingAs($this->user)->getJson('/api/v1/documentos-proyecto')->assertOk()->assertJsonPath('data.modules.0.key', 'planos')->assertJsonCount(4, 'data.modules.0.links');
    $this->getJson('/api/v1/documentos-proyecto/sugerencias')->assertForbidden();
});

it('valida las rutas y oculta las que el usuario no puede leer', function () {
    putFiles(['tecnica/a.pdf']);
    $post = fn (array $d) => $this->actingAs($this->admin)->postJson('/api/v1/documentos-proyecto', ['module' => 'manuales', 'label' => 'M'] + $d);
    $post(['kind' => 'file', 'target' => 'tecnica/no-existe.pdf'])->assertUnprocessable();
    $post(['kind' => 'url', 'target' => 'javascript:alert(1)'])->assertUnprocessable();
    $post(['kind' => 'url', 'target' => 'https://docs.google.com/forms/x'])->assertCreated();
    $post(['kind' => 'file', 'target' => 'tecnica/a.pdf'])->assertCreated();

    // Carpeta de otro proyecto
    $other = Project::create(['code' => 'caona', 'name' => 'Caona', 'is_active' => true]);
    $this->admin->projects()->attach($other);
    $this->withHeader('X-Project-Id', '')->putJson('/api/v1/documental/project-folders', ['folder_path' => 'tecnica', 'project_id' => $other->id])->assertOk();
    $this->withHeader('X-Project-Id', (string) $this->project->id)->getJson('/api/v1/documentos-proyecto')
        ->assertJsonPath('data.modules.14.key', 'manuales')->assertJsonCount(1, 'data.modules.14.links');
});

it('solo el editor asignado modifica el archivo, ni siquiera quien administra', function () {
    putFiles(['tecnica/LICENCIAS/Cuadro.xlsx', 'tecnica/LICENCIAS/otro.pdf']);
    $this->actingAs($this->admin)->postJson('/api/v1/documentos-proyecto', [
        'module' => 'licencias', 'label' => 'Cuadro', 'kind' => 'file', 'target' => 'tecnica/LICENCIAS/Cuadro.xlsx', 'editor_user_id' => $this->user->id,
    ])->assertCreated();

    $rename = fn (string $path, string $type, string $name) => $this->postJson('/api/v1/documental/rename', ['old_path' => $path, 'type' => $type, 'new_name' => $name]);
    $this->deleteJson('/api/v1/documental/item', ['path' => 'tecnica/LICENCIAS/Cuadro.xlsx', 'type' => 'file'])->assertForbidden();
    $this->deleteJson('/api/v1/documental/item', ['path' => 'tecnica/LICENCIAS', 'type' => 'folder'])->assertForbidden();
    $rename('tecnica/LICENCIAS/Cuadro.xlsx', 'file', 'x.xlsx')->assertForbidden();
    $this->deleteJson('/api/v1/documental/item', ['path' => 'tecnica/LICENCIAS/otro.pdf', 'type' => 'file'])->assertOk();

    // Al renombrar, la ruta del menú y el bloqueo siguen al archivo
    $this->actingAs($this->user);
    $rename('tecnica/LICENCIAS', 'folder', 'LICENCIAS SM')->assertOk();
    expect(ProjectDocumentLink::first()->target)->toBe('tecnica/LICENCIAS SM/Cuadro.xlsx');
    // Servicio nuevo: en las pruebas el controlador se reutiliza entre peticiones y conserva los bloqueos ya leídos
    $service = app(\App\Http\Modules\Documental\Service\DocumentalService::class);
    expect($service->getUserPermissionsForPath($this->admin, 'tecnica/LICENCIAS SM/Cuadro.xlsx')['can_delete'])->toBeFalse()
        ->and($service->getUserPermissionsForPath($this->user, 'tecnica/LICENCIAS SM/Cuadro.xlsx')['can_delete'])->toBeTrue();
});

function comparisonFile(float $structure, string $sheetName = 'COMPARATIVO GERENCIA'): void
{
    $book = new Spreadsheet();
    $sheet = $book->getActiveSheet()->setTitle($sheetName);
    $sheet->fromArray(['Rubro', 'Ideal s/ventas', 'Ideal gerencia % del directo', 'T3 Mano de obra ($)', 'T3 Insumos ($)', 'T3 Todo costo', 'T3 Total ($)', 'MO', 'Ins', 'TC', 'T3 % del directo', 'Diferencia (%)', 'Diferencia ($)', 'Estado', 'Torre 2 real'], null, 'A9');
    $sheet->fromArray(['Estructura', 0.1, 0.22, 10, 20, 0, $structure, 0, 0, 0, 0.6, 0.38, 5, 'Por encima del ideal', 0.3], null, 'A10');
    $sheet->fromArray(['TOTAL COSTOS DIRECTOS', 0.5, 1, 10, 20, 0, '=G10', 0, 0, 0, 1, 0, 0, null, 1], null, 'A11');
    $file = tempnam(sys_get_temp_dir(), 'cmp');
    (new Xlsx($book))->save($file);
    Storage::disk('s3')->put('tecnica/ppto.xlsx', file_get_contents($file));
    unlink($file);
}

it('guarda un corte mensual del comparativo y lo compara con el anterior', function () {
    $url = "/api/v1/comparativo-gerencia/towers/{$this->t3->id}";
    comparisonFile(100);
    $this->actingAs($this->admin)->postJson($url, ['period' => '2026-11', 'path' => 'tecnica/ppto.xlsx'])->assertOk();
    comparisonFile(150);
    $this->postJson($url, ['period' => '2026-12', 'path' => 'tecnica/ppto.xlsx'])->assertOk()
        ->assertJsonPath('data.periods', ['2026-12', '2026-11'])
        ->assertJsonPath('data.cut.rows.0.status', 'Por encima del ideal');
    $cut = $this->getJson($url)->assertOk()->json('data.cut');
    expect($cut['rows'][0]['change'])->toEqual(50)->and($cut['total']['total'])->toEqual(150)->and($cut['previous']['total'])->toEqual(100);

    // Recargar el mismo mes lo reemplaza
    $this->postJson($url, ['period' => '2026-12', 'path' => 'tecnica/ppto.xlsx'])->assertOk();
    expect(CostComparison::count())->toBe(2);

    comparisonFile(1, 'OTRA');
    $this->postJson($url, ['period' => '2026-12', 'path' => 'tecnica/ppto.xlsx'])->assertJsonValidationErrors('path');
    $this->actingAs($this->user)->getJson($url)->assertForbidden();
});

it('lista los vencimientos de pólizas de los contratos del proyecto activo', function () {
    $this->admin->givePermissionTo('contratacion.ver');
    $contract = fn (Project $project, ?Tower $tower, string $status = 'activo') => DB::table('contratacion_contracts')->insertGetId([
        'project_id' => $project->id, 'tower_id' => $tower?->id, 'contract_code' => 'C-1', 'consecutive' => '1', 'contractor_name' => 'Contratista', 'object' => 'Obra', 'status' => $status,
    ]);
    $policy = fn (int $id, string $date) => DB::table('contratacion_policies')->insert(['contract_id' => $id, 'policy_type' => 'Cumplimiento', 'expires_at' => $date]);
    $own = $contract($this->project, $this->t3);
    $policy($own, now()->addDays(200)->toDateString());
    $policy($own, now()->subDays(2)->toDateString());
    $policy($own, now()->addDays(10)->toDateString());
    $policy($contract(Project::create(['code' => 'otro', 'name' => 'Otro', 'is_active' => true]), null), now()->toDateString());

    $data = $this->actingAs($this->admin)->getJson('/api/v1/documentos-proyecto/polizas')->assertOk()->assertJsonCount(3, 'data')->json('data');
    expect(array_column($data, 'status'))->toBe(['vencida', 'por_vencer', 'vigente'])->and($data[0]['days'])->toBe(-2)->and($data[0]['tower']['id'])->toBe($this->t3->id);
    $this->actingAs($this->user)->getJson('/api/v1/documentos-proyecto/polizas')->assertForbidden();
});
