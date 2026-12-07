<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\CuentasCobro\Mail\CuentaCobroNotificationMail;
use App\Http\Modules\CuentasCobro\Models\CuentaCobro;
use App\Http\Modules\CuentasCobro\Models\CuentaCobroTipo;
use App\Http\Modules\CuentasCobro\Service\CuentaCobroWorkflow;
use App\Http\Modules\Ftra\Models\FtraContractor;
use App\Http\Modules\Pagos\Mail\AccountingApprovalMail;
use App\Http\Modules\Pagos\Models\PagoCuenta;
use App\Http\Modules\Users\Models\User;
use App\Services\DirectUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    config([
        'cuentas_cobro.stage_emails' => ['director_obra' => ['director@example.com'], 'gerencia' => ['gerencia@example.com']],
        'cuentas_cobro.monitor' => [],
        'cortes.multifox_emails' => ['paula@example.com'],
        'cortes.multifox_allowed_domains' => [],
    ]);

    // S3 simulado: el archivo queda en la carpeta que se pide
    $this->mock(DirectUploadService::class, function ($mock) {
        // Los servicios de cada módulo se identifican para la auditoría documental
        $mock->shouldReceive('forModule')->andReturnSelf();
        $mock->shouldReceive('claimUpload')->andReturnUsing(fn ($token, $user, $directory) => [
            'file_name' => "{$token}.pdf",
            'file_path' => "{$directory}/{$token}.pdf",
            'file_size' => 1000,
            'file_mime' => 'application/pdf',
        ]);
        $mock->shouldReceive('cleanSegment')->andReturnUsing(fn ($value) => trim($value));
    });

    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->contractor = FtraContractor::create(['name' => 'SEGURIDAD TOTAL SAS', 'nit' => '902']);
    $this->sst = CuentaCobroTipo::where('name', 'SST')->firstOrFail();
    $this->general = CuentaCobroTipo::where('name', 'Servicios generales')->firstOrFail();

    Permission::firstOrCreate(['name' => 'cortes.multifox', 'guard_name' => 'web']);
    $user = fn (string $email, array $permissions) => tap(
        User::create(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'secret']),
        fn (User $u) => $u->givePermissionTo([...$permissions, 'cuentas_cobro.ver', 'proyectos.ver_todos'])
    );
    $this->residente = $user('residente@example.com', ['cuentas_cobro.crear']);
    $this->director = $user('director@example.com', ['cuentas_cobro.aprobar_director']);
    $this->gerencia = $user('gerencia@example.com', ['cuentas_cobro.aprobar_gerencia']);
    $this->paula = $user('paula@example.com', ['cortes.multifox']);
    $this->admin = $user('admin@example.com', ['cuentas_cobro.parametrizar']);
    $this->contador = $user('contador@example.com', ['cuentas_cobro.aprobar_contabilidad', 'correos.cuentas_cobro.aprobacion_contable']);
});

function aprobarContabilidad(CuentaCobro $cuenta): void
{
    test()->actingAs(test()->contador)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/accounting", ['decision' => 'aprobar'])
        ->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_EN_PAGOS);
}

function radicarCuenta(array $overrides = [])
{
    return test()->actingAs(test()->residente)->postJson('/api/v1/cuentas-cobro', [
        'tipo_id' => test()->sst->id,
        'project_id' => test()->project->id,
        'contractor_id' => test()->contractor->id,
        'document_number' => 'C-C 12',
        'amount' => 3500000,
        'description' => 'SST octubre',
        'upload_token' => (string) Str::uuid(),
        'attachment_tokens' => [(string) Str::uuid()],
        ...$overrides,
    ]);
}

function aprobarCuenta(CuentaCobro $cuenta): void
{
    test()->actingAs(test()->director)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/review", ['decision' => 'aprobar'])->assertOk();
    test()->actingAs(test()->gerencia)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/review", ['decision' => 'aprobar'])->assertOk();
}

function cuentaMailTo(string $event, string $email): bool
{
    return Mail::sent(CuentaCobroNotificationMail::class, fn ($m) => $m->event === $event && $m->hasTo($email))->isNotEmpty();
}

test('SST exige adjunto; los indirectos siempre llevan anexo y una directa sin tipo que lo exija se radica sin él', function () {
    radicarCuenta(['attachment_tokens' => []])->assertStatus(422)
        ->assertJsonPath('message', 'Las cuentas de cobro de General / Indirectos requieren el archivo anexo.');

    radicarCuenta()->assertCreated()->assertJsonPath('data.code', 'CC-0001')->assertJsonCount(1, 'data.adjuntos');
    radicarCuenta(['tipo_id' => $this->general->id, 'attachment_tokens' => []])->assertStatus(422);

    $tower = \App\Http\Modules\Configuracion\Models\Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 1']);
    radicarCuenta(['tipo_id' => $this->sst->id, 'tower_id' => $tower->id, 'attachment_tokens' => []])->assertStatus(422)
        ->assertJsonPath('message', 'Las cuentas de cobro de SST requieren adjunto: Informe SST y soportes de seguridad social.');
    radicarCuenta(['tipo_id' => $this->general->id, 'tower_id' => $tower->id, 'attachment_tokens' => []])->assertCreated();

    expect(CuentaCobro::first()->storage_path)->toBe('tecnica/Cuentas de Cobro/San Miguel/SST/CC-0001')
        ->and(cuentaMailTo(CuentaCobroNotificationMail::EVENT_SUBMITTED, 'director@example.com'))->toBeTrue();
});

test('indirecta: Director de Obra, Gerencia y Contabilidad, sin Multifox, y pasa al cuadro de pagos', function () {
    radicarCuenta()->assertCreated()->assertJsonPath('data.is_directa', false);
    $cuenta = CuentaCobro::first();
    aprobarCuenta($cuenta);

    $cuenta->refresh();
    expect($cuenta->status)->toBe(CuentaCobroWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE)
        ->and($cuenta->current_step)->toBeNull()
        ->and(cuentaMailTo(CuentaCobroNotificationMail::EVENT_MULTIFOX_REVIEW, 'paula@example.com'))->toBeFalse()
        ->and(cuentaMailTo(CuentaCobroNotificationMail::EVENT_APPROVED, 'residente@example.com'))->toBeTrue()
        ->and(Mail::sent(AccountingApprovalMail::class, fn ($m) => $m->event === AccountingApprovalMail::EVENT_PENDING && $m->hasTo('contador@example.com'))->isNotEmpty())->toBeTrue()
        ->and(PagoCuenta::count())->toBe(0);

    // Paula ya no interviene
    $this->actingAs($this->paula)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/multifox-decision", ['requires_multifox' => false])->assertStatus(422);

    $this->actingAs($this->residente)->getJson("/api/v1/cuentas-cobro/{$cuenta->id}")->assertOk()
        ->assertJsonCount(3, 'data.progress')
        ->assertJsonPath('data.progress.2.key', CuentaCobroWorkflow::STEP_APROBACION_CONTABLE)
        ->assertJsonPath('data.progress.2.state', 'actual');

    aprobarContabilidad($cuenta);

    $pago = PagoCuenta::first();
    expect($cuenta->fresh()->requires_multifox)->toBeNull()
        ->and($pago->source_type)->toBe(PagoCuenta::SOURCE_CUENTA_COBRO)
        ->and($pago->cuenta_cobro_id)->toBe($cuenta->id)
        ->and((float) $pago->amount)->toBe(3500000.0)
        ->and($pago->concept)->toContain('CC-0001 · SST')
        ->and(cuentaMailTo(CuentaCobroNotificationMail::EVENT_IN_PAYMENTS, 'residente@example.com'))->toBeTrue();
});

test('un frente marcado como indirecto sigue el flujo de indirectos, no el del ERP', function () {
    $tower = \App\Http\Modules\Configuracion\Models\Tower::create(['project_id' => $this->project->id, 'name' => 'INDIRECTOS', 'code' => 'IND', 'is_indirect' => true]);

    $this->actingAs($this->residente)->getJson('/api/v1/cuentas-cobro/catalogs')->assertOk()
        ->assertJsonPath('data.projects.1.towers.0.is_indirect', true);

    radicarCuenta(['tipo_id' => $this->general->id, 'tower_id' => $tower->id, 'attachment_tokens' => []])->assertStatus(422);
    radicarCuenta(['tipo_id' => $this->general->id, 'tower_id' => $tower->id])->assertCreated()->assertJsonPath('data.is_directa', false);
    $cuenta = CuentaCobro::first();
    aprobarCuenta($cuenta);

    expect($cuenta->fresh()->status)->toBe(CuentaCobroWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE)
        ->and($cuenta->fresh()->current_step)->toBeNull()
        ->and(cuentaMailTo(CuentaCobroNotificationMail::EVENT_STEP_PENDING, 'residente@example.com'))->toBeFalse();

    aprobarContabilidad($cuenta);
    expect(PagoCuenta::first()->frente)->toBe('INDIRECTOS');
});

test('Contabilidad confirma o corrige el valor con el que la cuenta pasa al cuadro de pagos', function () {
    radicarCuenta()->assertCreated();
    $cuenta = CuentaCobro::first();
    aprobarCuenta($cuenta);

    $this->actingAs($this->contador)->getJson("/api/v1/cuentas-cobro/{$cuenta->id}")->assertOk()
        ->assertJsonPath('data.payable_amount', 3500000);

    $this->actingAs($this->contador)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/accounting", ['decision' => 'aprobar', 'amount' => 3200000])
        ->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_EN_PAGOS);

    expect((float) PagoCuenta::first()->amount)->toBe(3200000.0)
        ->and((float) $cuenta->fresh()->amount)->toBe(3200000.0)
        ->and($cuenta->history()->where('comment', 'like', '%ajustó el valor%')->exists())->toBeTrue();
});

test('si Contabilidad devuelve una indirecta, vuelve a quien la radicó y al reenviarla empieza con el Director de Obra', function () {
    radicarCuenta()->assertCreated();
    $cuenta = CuentaCobro::first();
    aprobarCuenta($cuenta);

    $this->actingAs($this->contador)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/accounting", ['decision' => 'devolver', 'comment' => 'Revisar el valor'])
        ->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_DEVUELTA)
        ->assertJsonPath('data.can_resubmit', false)
        ->assertJsonPath('message', 'Cuenta de cobro devuelta a quien la radicó.');
    expect(cuentaMailTo(CuentaCobroNotificationMail::EVENT_RETURNED, 'residente@example.com'))->toBeTrue()
        ->and(PagoCuenta::count())->toBe(0);

    $this->actingAs($this->residente)->getJson("/api/v1/cuentas-cobro/{$cuenta->id}")->assertOk()
        ->assertJsonPath('data.can_resubmit', true)
        ->assertJsonPath('data.returned_stage_label', 'Aprobación Contabilidad')
        ->assertJsonPath('data.progress.2.state', 'devuelto');

    $this->actingAs($this->residente)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/resubmit", [
        'tipo_id' => $this->sst->id, 'project_id' => $this->project->id, 'contractor_id' => $this->contractor->id,
        'document_number' => 'C-C 12', 'amount' => 3400000,
    ])->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_DIRECTOR);

    aprobarCuenta($cuenta);
    aprobarContabilidad($cuenta);
    expect((float) PagoCuenta::first()->amount)->toBe(3400000.0);
});

test('una indirecta del flujo anterior que quedó en Multifox lo termina con Paula', function () {
    radicarCuenta()->assertCreated();
    $cuenta = CuentaCobro::first();
    $cuenta->update(['status' => CuentaCobroWorkflow::STATUS_PENDIENTE_REVISION, 'current_stage' => null, 'approved_at' => now()]);

    $this->actingAs($this->paula)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/multifox-decision", ['requires_multifox' => true])
        ->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_MULTIFOX);
    $this->actingAs($this->paula)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/multifox", ['multifox_number' => 'MF-900', 'upload_token' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE);

    // Contabilidad la devuelve: vuelve al cargue de Multifox y se avisa a Paula
    $this->actingAs($this->contador)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/accounting", ['decision' => 'devolver', 'comment' => 'Revisar el valor'])
        ->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_MULTIFOX);
    expect($cuenta->fresh()->multifox_number)->toBeNull()
        ->and(Mail::sent(AccountingApprovalMail::class, fn ($m) => $m->event === AccountingApprovalMail::EVENT_RETURNED && $m->hasTo('paula@example.com'))->isNotEmpty())->toBeTrue();

    $this->actingAs($this->paula)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/multifox", ['multifox_number' => 'MF-900'])->assertOk();
    aprobarContabilidad($cuenta);

    expect($cuenta->fresh()->multifox_number)->toBe('MF-900')
        ->and(PagoCuenta::count())->toBe(1);
});

test('devuelta y reenviada: los adjuntos anteriores cuentan para el tipo que los exige', function () {
    radicarCuenta()->assertCreated();
    $cuenta = CuentaCobro::first();

    $this->actingAs($this->director)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/review", ['decision' => 'devolver', 'comment' => 'Falta la planilla'])->assertOk();
    expect(cuentaMailTo(CuentaCobroNotificationMail::EVENT_RETURNED, 'residente@example.com'))->toBeTrue();

    $this->actingAs($this->residente)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/resubmit", [
        'tipo_id' => $this->sst->id, 'project_id' => $this->project->id, 'contractor_id' => $this->contractor->id,
        'document_number' => 'C-C 12', 'amount' => 3500000, 'attachment_tokens' => [(string) Str::uuid()],
    ])->assertOk()->assertJsonCount(2, 'data.adjuntos')->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_DIRECTOR);
});

test('CRUD de tipos: crear, editar y eliminar; con cuentas se desactiva', function () {
    $this->actingAs($this->residente)->getJson('/api/v1/cuentas-cobro/tipos')->assertForbidden();

    $id = $this->actingAs($this->admin)->postJson('/api/v1/cuentas-cobro/tipos', [
        'name' => 'Topografía', 'requires_attachment' => true, 'attachment_hint' => 'Informe topográfico',
    ])->assertCreated()->json('data.id');

    $this->actingAs($this->admin)->putJson("/api/v1/cuentas-cobro/tipos/{$id}", ['name' => 'Topografía', 'requires_attachment' => false])
        ->assertOk()->assertJsonPath('data.requires_attachment', false)->assertJsonPath('data.attachment_hint', null);
    $this->actingAs($this->admin)->postJson('/api/v1/cuentas-cobro/tipos', ['name' => 'topografía ', 'requires_attachment' => false])->assertStatus(422);

    $this->actingAs($this->admin)->deleteJson("/api/v1/cuentas-cobro/tipos/{$id}")->assertOk()->assertJsonPath('deleted', true);

    radicarCuenta()->assertCreated();
    $this->actingAs($this->admin)->deleteJson("/api/v1/cuentas-cobro/tipos/{$this->sst->id}")->assertOk()->assertJsonPath('deleted', false);
    expect($this->sst->fresh()->is_active)->toBeFalse();

    // Un tipo inactivo ya no se puede usar
    radicarCuenta()->assertStatus(422);
});

test('el correo se renderiza con los datos de la cuenta de cobro', function () {
    radicarCuenta()->assertCreated();

    $html = (new CuentaCobroNotificationMail(CuentaCobro::first(), CuentaCobroNotificationMail::EVENT_MULTIFOX_REVIEW, CuentaCobroWorkflow::STEP_MULTIFOX))->render();

    expect($html)->toContain('CC-0001 · SST')->toContain('SEGURIDAD TOTAL SAS')->toContain('$3.500.000')->toContain('¿Requiere Multifox?');
});

test('la cuenta directa (con frente) sigue cargue ERP, factura de Facturas del mes, liquidación ERP y Contabilidad', function () {
    $this->mock(DirectUploadService::class, function ($mock) {
        $mock->shouldReceive('forModule')->andReturnSelf();
        $mock->shouldReceive('claimUpload')->andReturnUsing(fn ($token, $user, $directory) => [
            'file_name' => "{$token}.pdf", 'file_path' => "{$directory}/{$token}.pdf", 'file_size' => 1000, 'file_mime' => 'application/pdf',
        ]);
        $mock->shouldReceive('cleanSegment')->andReturnUsing(fn ($value) => trim($value));
        $mock->shouldReceive('copyTo')->andReturnUsing(fn ($path, $directory) => "{$directory}/" . basename($path));
    });
    $tower = \App\Http\Modules\Configuracion\Models\Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 1']);
    $this->residente->givePermissionTo('cortes.ver');

    radicarCuenta(['tower_id' => $tower->id])->assertCreated()->assertJsonPath('data.is_directa', true);
    $cuenta = CuentaCobro::first();
    aprobarCuenta($cuenta);

    // No pasa por Multifox: queda en el cargue ERP
    $cuenta->refresh();
    expect($cuenta->status)->toBe(CuentaCobroWorkflow::STATUS_PENDIENTE_ERP)
        ->and($cuenta->current_step)->toBe(CuentaCobroWorkflow::STEP_ERP)
        ->and(cuentaMailTo(CuentaCobroNotificationMail::EVENT_MULTIFOX_REVIEW, 'paula@example.com'))->toBeFalse()
        ->and(cuentaMailTo(CuentaCobroNotificationMail::EVENT_STEP_PENDING, 'residente@example.com'))->toBeTrue();
    $this->actingAs($this->paula)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/multifox-decision", ['requires_multifox' => false])->assertStatus(422);

    // El cargue ERP lo hace quien la radicó o quien tenga cuentas_cobro.cargar_erp
    $this->actingAs($this->director)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/documents", ['number' => 'ERP-1', 'upload_token' => (string) Str::uuid()])
        ->assertStatus(422);
    $erp = User::create(['name' => 'Erp', 'email' => 'erp@example.com', 'password' => 'secret']);
    $erp->givePermissionTo(['cuentas_cobro.ver', 'cuentas_cobro.cargar_erp', 'proyectos.ver_todos']);
    $this->actingAs($erp)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/documents", ['number' => 'ERP-1', 'upload_token' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_FACTURA)
        ->assertJsonPath('data.documents.0.step', CuentaCobroWorkflow::STEP_ERP);

    // La factura no se carga en el módulo: el residente la asocia desde Facturas del mes
    $this->actingAs($this->residente)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/documents", ['number' => 'FE 1', 'upload_token' => (string) Str::uuid()])
        ->assertStatus(422);
    $invoice = \App\Http\Modules\Facturacion\Models\FacturacionInvoice::create([
        'period' => '2026-11-01', 'contractor_id' => $this->contractor->id, 'supplier_name' => $this->contractor->name,
        'document_type' => 'factura', 'invoice_number' => '77', 'amount' => 3400000, 'file_name' => 'FE 77.pdf',
        'file_path' => 'contabilidad/2026-11/FE 77.pdf', 'file_size' => 10, 'uploaded_by' => $this->admin->id, 'status' => 'pendiente',
    ]);
    $this->actingAs($this->residente)->getJson('/api/v1/facturacion/targets')->assertOk()
        ->assertJsonPath('data.cuentas_cobro.0.id', $cuenta->id);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'cuenta_cobro', 'target_id' => $cuenta->id])
        ->assertOk();
    expect($invoice->fresh()->cuenta_cobro_id)->toBe($cuenta->id)
        ->and($cuenta->fresh()->status)->toBe(CuentaCobroWorkflow::STATUS_PENDIENTE_LIQUIDACION);

    // Liquidación ERP: pasa a Contabilidad, que la devuelve a la liquidación y luego la aprueba
    $this->actingAs($this->residente)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/documents", ['number' => 'LIQ-1', 'upload_token' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE);
    $this->actingAs($this->contador)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/accounting", ['decision' => 'devolver', 'comment' => 'Liquidación errada'])
        ->assertOk()->assertJsonPath('data.status', CuentaCobroWorkflow::STATUS_PENDIENTE_LIQUIDACION);
    expect(PagoCuenta::count())->toBe(0);
    $this->actingAs($erp)->postJson("/api/v1/cuentas-cobro/{$cuenta->id}/documents", ['number' => 'LIQ-2', 'upload_token' => (string) Str::uuid()])
        ->assertCreated();
    aprobarContabilidad($cuenta);

    $pago = PagoCuenta::first();
    // Sin valor explícito pasa con el de la factura asociada, no con el radicado
    expect($pago->frente)->toBe('TORRE 1')
        ->and((float) $pago->amount)->toBe(3400000.0)
        ->and((float) $cuenta->fresh()->amount)->toBe(3400000.0);
    $this->actingAs($this->residente)->getJson("/api/v1/cuentas-cobro/{$cuenta->id}")->assertOk()
        ->assertJsonCount(3, 'data.documents')
        ->assertJsonPath('data.progress.2.key', CuentaCobroWorkflow::STEP_ERP)
        ->assertJsonPath('data.progress.4.state', 'aprobado')
        ->assertJsonPath('data.progress.5.state', 'aprobado');
});

test('quitar la factura mal asociada a una cuenta directa quita también la liquidación y vuelve a esperar factura', function () {
    $tower = \App\Http\Modules\Configuracion\Models\Tower::create(['project_id' => $this->project->id, 'name' => 'TORRE 1']);
    $cuenta = CuentaCobro::create([
        'code' => 'CC-0099', 'tipo_id' => $this->sst->id, 'project_id' => $this->project->id, 'tower_id' => $tower->id,
        'contractor_id' => $this->contractor->id, 'document_number' => 'C-C 1', 'amount' => 1000000,
        'status' => CuentaCobroWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE, 'current_step' => null,
        'storage_path' => 'x/cc', 'file_name' => 'cc.pdf', 'file_path' => 'x/cc/cc.pdf', 'created_by' => $this->residente->id,
    ]);
    foreach (['erp' => 'ERP-1', 'factura' => 'FE 5', 'liquidacion_erp' => 'LIQ-1'] as $step => $number) {
        $cuenta->documents()->create(['step' => $step, 'number' => $number, 'file_name' => "{$step}.pdf", 'file_path' => "x/cc/{$step}.pdf", 'uploaded_by' => $this->residente->id]);
    }
    $invoice = \App\Http\Modules\Facturacion\Models\FacturacionInvoice::create([
        'period' => '2026-11-01', 'contractor_id' => $this->contractor->id, 'supplier_name' => 'X', 'document_type' => 'factura',
        'invoice_number' => '5', 'file_name' => 'fe.pdf', 'file_path' => 'contabilidad/fe.pdf', 'file_size' => 10,
        'status' => 'procesada', 'target_type' => 'cuenta_cobro', 'cuenta_cobro_id' => $cuenta->id, 'processed_by' => $this->residente->id, 'processed_at' => now(),
    ]);
    $this->mock(\App\Http\Modules\Facturacion\Service\FacturacionStorageService::class, fn ($mock) => $mock->shouldReceive('delete'));
    Permission::firstOrCreate(['name' => 'facturacion.eliminar', 'guard_name' => 'web']);
    $this->admin->givePermissionTo('facturacion.eliminar');

    $this->actingAs($this->admin)->deleteJson("/api/v1/facturacion/{$invoice->id}", ['reason' => 'Factura equivocada'])->assertOk();

    $cuenta->refresh();
    expect($cuenta->status)->toBe(CuentaCobroWorkflow::STATUS_PENDIENTE_FACTURA)
        ->and($cuenta->current_step)->toBe(CuentaCobroWorkflow::STEP_FACTURA)
        ->and($cuenta->documents()->pluck('step')->all())->toBe(['erp']);
});
