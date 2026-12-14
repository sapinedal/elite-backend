<?php

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Cortes\Models\Corte;
use App\Http\Modules\Cortes\Models\CorteInvoice;
use App\Http\Modules\Cortes\Service\CorteWorkflow;
use App\Http\Modules\Facturacion\Models\FacturacionInvoice;
use App\Http\Modules\Facturacion\Service\FacturacionStorageService;
use App\Http\Modules\Ftra\Models\FtraContractor;
use App\Http\Modules\Ordenes\Models\Orden;
use App\Http\Modules\Ordenes\Service\OrdenWorkflow;
use App\Http\Modules\Users\Models\User;
use App\Services\DirectUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    $this->travelTo(now()->setDate(2026, 10, 29)->setTime(9, 0));

    // S3 simulado: cada token "sube" un archivo a la carpeta que le corresponde; se registran los archivos eliminados
    $this->deleted = [];
    $this->mock(FacturacionStorageService::class, function ($mock) {
        $mock->shouldReceive('claimInvoiceFile')->andReturnUsing(fn ($token, $user, $period) => [
            'file_name' => "{$token}.pdf",
            'file_path' => 'contabilidad/' . FacturacionStorageService::monthLabel($period) . "/{$token}.pdf",
            'file_size' => 1000,
            'file_mime' => 'application/pdf',
        ]);
        $mock->shouldReceive('claimSupportFile')->andReturnUsing(fn ($token) => [
            'file_name' => "soporte-{$token}.png",
            'file_path' => "contabilidad/OCTUBRE 2026/Soportes/x/soporte-{$token}.png",
            'file_size' => 500,
            'file_mime' => 'image/png',
        ]);
        $mock->shouldReceive('delete')->andReturnUsing(function ($path) {
            $this->deleted[] = $path;
        });
        $mock->shouldReceive('monthFolder')->andReturn('contabilidad/OCTUBRE 2026');
    });

    // Copia de la factura a la carpeta del corte / orden al asociarla
    $this->mock(DirectUploadService::class, function ($mock) {
        // Los servicios de cada módulo se identifican para la auditoría documental
        $mock->shouldReceive('forModule')->andReturnSelf();
        $mock->shouldReceive('copyTo')->andReturnUsing(fn ($path, $directory) => "{$directory}/" . basename($path));
        $mock->shouldReceive('cleanSegment')->andReturnUsing(fn ($value) => trim($value));
    });

    $this->project = Project::create(['code' => 'vis', 'name' => 'San Miguel', 'is_active' => true]);
    $this->contractor = FtraContractor::create(['name' => 'INVALGO SAS', 'nit' => '900']);

    $this->contabilidad = makeUser();
    $this->contabilidad->givePermissionTo(['cortes.facturar', 'cortes.ver', 'proyectos.ver_todos']);

    $this->residente = makeUser();
    $this->residente->givePermissionTo(['cortes.ver', 'cortes.crear', 'ordenes.ver', 'ordenes.crear']);
    $this->residente->projects()->attach($this->project->id);

    $this->otroResidente = makeUser();
    $this->otroResidente->givePermissionTo(['cortes.ver', 'cortes.crear']);
});

function makeUser(): User
{
    return User::create(['name' => fake()->name(), 'email' => fake()->unique()->safeEmail(), 'password' => 'secret']);
}

function makeCorte(User $owner, string $status = CorteWorkflow::STATUS_APROBADO, ?int $contractorId = null): Corte
{
    return Corte::create([
        'code' => 'C-' . fake()->unique()->numberBetween(1000, 9999),
        'project_id' => test()->project->id,
        'contractor_id' => $contractorId ?? test()->contractor->id,
        'status' => $status,
        'file_name' => 'corte.pdf',
        'file_path' => 'tecnica/corte.pdf',
        'created_by' => $owner->id,
        'approved_at' => $status === CorteWorkflow::STATUS_APROBADO ? now()->subDays(5) : null,
    ]);
}

function uploadInvoice(array $overrides = []): FacturacionInvoice
{
    test()->actingAs(test()->contabilidad)->postJson('/api/v1/facturacion', [
        'period' => '2026-10',
        'document_type' => 'factura',
        'invoice_number' => '335',
        'contractor_id' => test()->contractor->id,
        'amount' => 1500000,
        'upload_token' => (string) Str::uuid(),
        ...$overrides,
    ])->assertCreated();

    return FacturacionInvoice::latest('id')->first();
}

function supports(): array
{
    return ['support_tokens' => [(string) Str::uuid(), (string) Str::uuid()]];
}

test('contabilidad carga la factura en la carpeta del mes y queda pendiente de obra', function () {
    $invoice = uploadInvoice();

    expect($invoice->status)->toBe(FacturacionInvoice::STATUS_PENDIENTE)
        ->and($invoice->file_path)->toStartWith('contabilidad/OCTUBRE 2026/')
        ->and($invoice->documentNumber())->toBe('FE 335')
        ->and($invoice->supplier_name)->toBe('INVALGO SAS');

    // El residente no puede cargar facturas
    $this->actingAs($this->residente)->postJson('/api/v1/facturacion', [
        'period' => '2026-10', 'document_type' => 'factura', 'invoice_number' => '1', 'supplier_name' => 'X', 'upload_token' => (string) Str::uuid(),
    ])->assertForbidden();
});

test('el residente asocia la factura a su corte aprobado sin adjuntar soportes', function () {
    $corte = makeCorte($this->residente);
    $invoice = uploadInvoice();

    // La ve como sugerida porque su corte es de ese proveedor
    $this->actingAs($this->residente)->getJson('/api/v1/facturacion?scope=pending')
        ->assertOk()
        ->assertJsonPath('data.data.0.suggested', true)
        ->assertJsonPath('counts.suggested', 1);

    $this->actingAs($this->residente)->getJson('/api/v1/facturacion/targets')
        ->assertOk()->assertJsonPath('cortes', null)->assertJsonPath('data.cortes.0.id', $corte->id);

    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id, 'comment' => 'Corte 6634 Multifox'])
        ->assertOk()
        ->assertJsonPath('data.status', FacturacionInvoice::STATUS_PROCESADA)
        ->assertJsonPath('data.target.label', "Corte {$corte->code}");

    $invoice->refresh();
    $corteInvoice = CorteInvoice::first();

    expect($corte->fresh()->status)->toBe(CorteWorkflow::STATUS_FACTURADO)
        ->and($corteInvoice->invoice_number)->toBe('FE 335')
        ->and($corteInvoice->document_type)->toBe(CorteInvoice::TYPE_FACTURA_INICIAL)
        ->and((float) $corteInvoice->amount)->toBe(1500000.0)
        // La factura sigue en la carpeta del mes y queda copiada dentro de la carpeta del corte
        ->and($invoice->file_path)->toStartWith('contabilidad/OCTUBRE 2026/')
        ->and($corteInvoice->file_path)->toBe($corte->fresh()->storage_path . '/' . basename($invoice->file_path))
        ->and($invoice->corte_invoice_id)->toBe($corteInvoice->id)
        ->and($invoice->processed_by)->toBe($this->residente->id)
        // El soporte del corte lo carga Paula al confirmar en Multifox, no el residente al asociar
        ->and($invoice->supports()->count())->toBe(0)
        ->and($corte->history()->where('action', 'factura')->exists())->toBeTrue();

    // No se puede volver a asociar ni eliminar
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id, ...supports()])
        ->assertStatus(422);
    $this->actingAs($this->contabilidad)->deleteJson("/api/v1/facturacion/{$invoice->id}")->assertStatus(422);
});

test('solo el responsable del corte puede asociar y solo con las tres aprobaciones', function () {
    $ajeno = makeCorte($this->otroResidente);
    $enRevision = makeCorte($this->residente, CorteWorkflow::STATUS_PENDIENTE_DIRECTOR);
    $invoice = uploadInvoice();

    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $ajeno->id, ...supports()])
        ->assertStatus(422)->assertJsonPath('message', 'Solo el residente responsable puede asociar facturas a su corte.');

    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $enRevision->id, ...supports()])
        ->assertStatus(422);

    expect($invoice->fresh()->status)->toBe(FacturacionInvoice::STATUS_PENDIENTE);
});

test('Paula confirma Multifox con el soporte y queda en la carpeta del corte', function () {
    Permission::firstOrCreate(['name' => 'cortes.multifox', 'guard_name' => 'web']);
    $paula = makeUser();
    $paula->givePermissionTo(['cortes.ver', 'cortes.multifox', 'proyectos.ver_todos']);

    $this->mock(DirectUploadService::class, function ($mock) {
        // Los servicios de cada módulo se identifican para la auditoría documental
        $mock->shouldReceive('forModule')->andReturnSelf();
        $mock->shouldReceive('copyTo')->andReturnUsing(fn ($path, $directory) => "{$directory}/" . basename($path));
        $mock->shouldReceive('cleanSegment')->andReturnUsing(fn ($value) => trim($value));
        $mock->shouldReceive('claimUpload')->andReturnUsing(fn ($token, $user, $directory) => [
            'file_name' => 'Corte Multifox 6634.pdf',
            'file_path' => "{$directory}/Corte Multifox 6634.pdf",
            'file_size' => 2000,
            'file_mime' => 'application/pdf',
        ]);
        $mock->shouldReceive('requestUpload')->andReturn(['upload_token' => 'tok', 'upload_url' => 'https://s3/put', 'headers' => []]);
    });

    $corte = makeCorte($this->residente);
    $invoice = uploadInvoice();
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])
        ->assertOk();
    $corteInvoice = CorteInvoice::first();

    // Sin soporte no se confirma
    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/multifox")
        ->assertStatus(422)->assertJsonValidationErrors('upload_token');

    // El residente no puede confirmar Multifox
    $this->actingAs($this->residente)
        ->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/multifox", ['upload_token' => (string) Str::uuid()])
        ->assertStatus(422);

    $this->actingAs($paula)
        ->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/multifox", ['upload_token' => (string) Str::uuid()])
        ->assertOk();

    $corteInvoice->refresh();
    $folder = $corte->fresh()->storage_path;

    expect($corteInvoice->multifox_confirmed_at)->not->toBeNull()
        ->and($corteInvoice->multifox_file_path)->toBe("{$folder}/Corte Multifox 6634.pdf")
        ->and($corteInvoice->multifox_file_name)->toBe('Corte Multifox 6634.pdf')
        ->and($corte->history()->where('action', 'multifox')->value('file_path'))->toBe("{$folder}/Corte Multifox 6634.pdf");

    // Paula puede pedir la URL de carga aunque no radique cortes
    $this->actingAs($paula)->postJson('/api/v1/cortes/upload-url', ['file_name' => 'x.pdf', 'file_size' => 10])
        ->assertOk()->assertJsonPath('data.upload_token', 'tok');

    // Quien solo ve cortes (sin radicar ni Multifox) no puede subir archivos
    $soloVer = makeUser();
    $soloVer->givePermissionTo(['cortes.ver']);
    $this->actingAs($soloVer)->postJson('/api/v1/cortes/upload-url', ['file_name' => 'x.pdf', 'file_size' => 10])
        ->assertForbidden();
});

test('si contabilidad no registró el valor, se asocia sin pedirlo y Contabilidad lo indica al aprobar', function () {
    mockClaimUploads();
    Permission::firstOrCreate(['name' => 'cortes.multifox', 'guard_name' => 'web']);
    $paula = makeUser();
    $paula->givePermissionTo(['cortes.ver', 'cortes.multifox', 'proyectos.ver_todos']);
    $contador = makeUser();
    $contador->givePermissionTo(['cortes.ver', 'cortes.aprobar_contabilidad', 'proyectos.ver_todos']);

    $corte = makeCorte($this->residente);
    $invoice = uploadInvoice(['amount' => null]);

    // El residente asocia sin valor
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])
        ->assertOk();
    $corteInvoice = CorteInvoice::first();
    expect($corteInvoice->amount)->toBeNull();

    // Paula la carga en Multifox aunque no tenga valor
    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/multifox", ['upload_token' => (string) Str::uuid()])->assertOk();

    // Contabilidad no puede aprobar sin indicar el valor
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/accounting", ['decision' => 'aprobar'])->assertStatus(422);
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/accounting", ['decision' => 'aprobar', 'amount' => 800000])->assertOk();

    expect((float) $corteInvoice->fresh()->amount)->toBe(800000.0)
        ->and((float) $invoice->fresh()->amount)->toBe(800000.0)
        ->and((float) \App\Http\Modules\Pagos\Models\PagoCuenta::first()->amount)->toBe(800000.0);
});

test('el residente asocia la factura a su orden pendiente de factura y la orden avanza a la entrada', function () {
    $orden = Orden::create([
        'code' => 'ORD-0001',
        'description' => 'Cemento',
        'project_id' => $this->project->id,
        'chapter' => 'Estructura',
        'activity' => 'Concreto',
        'status' => OrdenWorkflow::STATUS_PENDIENTE_FACTURA,
        'current_step' => OrdenWorkflow::STEP_FACTURA,
        'storage_path' => 'tecnica/Ordenes/ORD-0001',
        'created_by' => $this->residente->id,
        'approved_at' => now()->subDays(3),
    ]);
    $invoice = uploadInvoice(['invoice_number' => '485126']);

    // Los soportes de la orden son opcionales: se asocia sin adjuntarlos
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'orden', 'target_id' => $orden->id])
        ->assertOk();

    $orden->refresh();
    $document = $orden->documents()->first();

    expect($orden->status)->toBe(OrdenWorkflow::STATUS_PENDIENTE_ENTRADA)
        ->and($document->number)->toBe('FE 485126')
        ->and($document->contractor_id)->toBe($this->contractor->id)
        ->and($document->file_path)->toStartWith('tecnica/Ordenes/ORD-0001/02 Factura proveedor/')
        ->and($invoice->fresh()->orden_document_id)->toBe($document->id);
});

test('el panel muestra a quién le falta factura y lo pendiente por proveedor', function () {
    makeCorte($this->residente);
    makeCorte($this->residente);
    makeCorte($this->otroResidente);
    $corte = makeCorte($this->residente);
    $processed = uploadInvoice();
    uploadInvoice(['invoice_number' => '336', 'contractor_id' => null, 'supplier_name' => 'NOTARIA 1', 'amount' => 100]);

    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$processed->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id, ...supports()])
        ->assertOk();

    $panel = $this->actingAs($this->contabilidad)->getJson('/api/v1/facturacion/panel?period=2026-10')->assertOk()->json('data');

    expect($panel['period_label'])->toBe('OCTUBRE 2026')
        ->and($panel['summary'])->toMatchArray(['total' => 2, 'processed' => 1, 'pending' => 1, 'cortes_waiting' => 3])
        ->and($panel['pending_by_supplier'][0]['supplier'])->toBe('NOTARIA 1')
        ->and($panel['residentes'][0]['id'])->toBe($this->residente->id)
        ->and($panel['residentes'][0]['cortes'])->toHaveCount(2)
        ->and($panel['residentes'][0]['cortes'][0]['days_waiting'])->toBe(5)
        ->and($panel['residentes'][0]['processed_in_period'])->toBe(1);

    // El panel es solo para Contabilidad
    $this->actingAs($this->residente)->getJson('/api/v1/facturacion/panel')->assertForbidden();
});

test('contabilidad corrige o elimina una factura pendiente', function () {
    $invoice = uploadInvoice();

    $this->actingAs($this->contabilidad)->putJson("/api/v1/facturacion/{$invoice->id}", [
        'document_type' => 'cuenta_cobro', 'invoice_number' => '15102026', 'contractor_id' => $this->contractor->id,
    ])->assertOk()->assertJsonPath('data.document_number', 'C-C 15102026');

    $this->actingAs($this->residente)->deleteJson("/api/v1/facturacion/{$invoice->id}")->assertForbidden();
    $this->actingAs($this->contabilidad)->deleteJson("/api/v1/facturacion/{$invoice->id}")->assertOk();

    expect(FacturacionInvoice::count())->toBe(0);
});

test('contabilidad pasa a indirecto una factura pendiente al editarla (y la puede devolver a obra)', function () {
    $invoice = uploadInvoice(['invoice_number' => '777', 'amount' => 500000]);

    // Solo Contabilidad edita
    $this->actingAs($this->residente)->putJson("/api/v1/facturacion/{$invoice->id}", [
        'document_type' => 'indirecto', 'invoice_number' => '777', 'contractor_id' => $this->contractor->id,
    ])->assertForbidden();

    $this->actingAs($this->contabilidad)->putJson("/api/v1/facturacion/{$invoice->id}", [
        'document_type' => 'indirecto', 'invoice_number' => '777', 'contractor_id' => $this->contractor->id, 'amount' => 500000,
    ])->assertOk()
        ->assertJsonPath('data.document_type', 'indirecto')
        ->assertJsonPath('data.document_number', 'IND 777')
        ->assertJsonPath('data.status', FacturacionInvoice::STATUS_PENDIENTE_CONTABLE)
        ->assertJsonPath('data.amount', null)
        ->assertJsonPath('data.target', null)
        ->assertJsonPath('data.can_edit', true)
        ->assertJsonPath('data.can_associate', false);

    $invoice->refresh();
    expect($invoice->status)->toBe(FacturacionInvoice::STATUS_PENDIENTE_CONTABLE)
        ->and($invoice->amount)->toBeNull()
        ->and($invoice->target_type)->toBeNull()
        ->and($invoice->corte_id)->toBeNull()
        ->and($invoice->orden_id)->toBeNull()
        ->and($invoice->anticipo_id)->toBeNull()
        ->and($invoice->pago_cuenta_id)->toBeNull();

    // Sale de las pendientes de obra y aparece en la pestaña de indirectos
    $this->actingAs($this->contabilidad)->getJson('/api/v1/facturacion?scope=pending')->assertOk()->assertJsonPath('counts.pending', 0);
    $this->actingAs($this->contabilidad)->getJson('/api/v1/facturacion?scope=indirectos')->assertOk()
        ->assertJsonPath('counts.indirectos', 1)
        ->assertJsonPath('data.data.0.id', $invoice->id)
        ->assertJsonPath('data.data.0.document_type_label', 'Indirecto');

    // Mientras no lo aprueben, se puede devolver a obra
    $this->actingAs($this->contabilidad)->putJson("/api/v1/facturacion/{$invoice->id}", [
        'document_type' => 'factura', 'invoice_number' => '777', 'contractor_id' => $this->contractor->id, 'amount' => 500000,
    ])->assertOk()->assertJsonPath('data.status', FacturacionInvoice::STATUS_PENDIENTE);
    expect((float) $invoice->fresh()->amount)->toBe(500000.0);
});

test('una factura ya asociada por obra no se puede pasar a indirecto', function () {
    $corte = makeCorte($this->residente);
    $invoice = uploadInvoice();
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id, ...supports()])
        ->assertOk();

    $this->actingAs($this->contabilidad)->putJson("/api/v1/facturacion/{$invoice->id}", [
        'document_type' => 'indirecto', 'invoice_number' => '335', 'contractor_id' => $this->contractor->id,
    ])->assertStatus(422);

    expect($invoice->fresh())->status->toBe(FacturacionInvoice::STATUS_PROCESADA)
        ->document_type->toBe('factura')
        ->corte_id->toBe($corte->id);
});

test('si la asociación falla, la copia en la carpeta del corte se elimina', function () {
    $first = makeCorte($this->residente);
    $second = makeCorte($this->residente);
    $original = uploadInvoice();
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$original->id}/associate", ['target_type' => 'corte', 'target_id' => $first->id, ...supports()])
        ->assertOk();

    // Mismo número "FE 335" de otro proveedor: el corte lo rechaza después de copiar el archivo
    $duplicated = uploadInvoice(['contractor_id' => null, 'supplier_name' => 'OTRO SAS']);
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$duplicated->id}/associate", ['target_type' => 'corte', 'target_id' => $second->id, ...supports()])
        ->assertStatus(422);

    expect($duplicated->fresh()->status)->toBe(FacturacionInvoice::STATUS_PENDIENTE)
        ->and($this->deleted)->toBe([$second->fresh()->storage_path . '/' . basename($duplicated->file_path)]);
});

function mockClaimUploads(): void
{
    test()->mock(DirectUploadService::class, function ($mock) {
        // Los servicios de cada módulo se identifican para la auditoría documental
        $mock->shouldReceive('forModule')->andReturnSelf();
        $mock->shouldReceive('copyTo')->andReturnUsing(fn ($path, $directory) => "{$directory}/" . basename($path));
        $mock->shouldReceive('cleanSegment')->andReturnUsing(fn ($value) => trim($value));
        $mock->shouldReceive('claimUpload')->andReturnUsing(fn ($token, $user, $directory) => [
            'file_name' => "{$token}.pdf",
            'file_path' => "{$directory}/{$token}.pdf",
            'file_size' => 2000,
            'file_mime' => 'application/pdf',
        ]);
    });
}

function accountingMail(string $event, string $email): bool
{
    return Mail::sent(\App\Http\Modules\Pagos\Mail\AccountingApprovalMail::class, fn ($m) => $m->event === $event && $m->hasTo($email))->isNotEmpty();
}

test('la factura cargada en Multifox pasa a cuentas por pagar solo con la aprobación de Contabilidad; si la devuelve vuelve a Multifox', function () {
    mockClaimUploads();
    Permission::firstOrCreate(['name' => 'cortes.multifox', 'guard_name' => 'web']);
    $paula = User::create(['name' => 'Paula', 'email' => 'paula@example.com', 'password' => 'secret']);
    $paula->givePermissionTo(['cortes.ver', 'cortes.multifox', 'proyectos.ver_todos']);
    $contador = User::create(['name' => 'Contador', 'email' => 'contador@example.com', 'password' => 'secret']);
    $contador->givePermissionTo(['cortes.ver', 'cortes.aprobar_contabilidad', 'correos.cortes.aprobacion_contable', 'proyectos.ver_todos']);

    $corte = makeCorte($this->residente);
    $invoice = uploadInvoice();
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])
        ->assertOk();
    $corteInvoice = CorteInvoice::first();

    // Contabilidad no aprueba lo que aún no está en Multifox
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/accounting", ['decision' => 'aprobar'])->assertStatus(422);

    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/multifox", ['upload_token' => (string) Str::uuid()])->assertOk()
        ->assertJsonPath('data.invoices.0.accounting_status', CorteInvoice::ACCOUNTING_PENDIENTE);
    expect(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(0)
        ->and(accountingMail('pending', 'contador@example.com'))->toBeTrue()
        // El botón del correo abre el corte sobre la pestaña de Contabilidad
        ->and(Mail::sent(\App\Http\Modules\Pagos\Mail\AccountingApprovalMail::class, fn ($m) => $m->event === 'pending'
            && str_ends_with($m->ctaUrl(), "/app/contratacion/cortes?corte={$corte->id}&tab=accounting"))->isNotEmpty())->toBeTrue();

    // Pestaña de Contabilidad y permisos
    $this->actingAs($contador)->getJson('/api/v1/cortes?scope=accounting')->assertOk()->assertJsonPath('counts.accounting', 1);
    $this->actingAs($this->residente)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/accounting", ['decision' => 'aprobar'])->assertForbidden();
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/accounting", ['decision' => 'devolver'])->assertStatus(422);

    // Devuelta: vuelve a Multifox (sin soporte) y se avisa a quien tiene cortes.multifox
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/accounting", ['decision' => 'devolver', 'comment' => 'Falta la captura de aprobación'])
        ->assertOk()->assertJsonPath('data.invoices.0.can_review_accounting', false);
    $corteInvoice->refresh();
    expect($corteInvoice->accounting_status)->toBe(CorteInvoice::ACCOUNTING_DEVUELTA)
        ->and($corteInvoice->multifox_confirmed_at)->toBeNull()
        ->and($corteInvoice->multifox_file_path)->toBeNull()
        ->and(accountingMail('returned', 'paula@example.com'))->toBeTrue()
        ->and(Mail::sent(\App\Http\Modules\Pagos\Mail\AccountingApprovalMail::class, fn ($m) => $m->event === 'returned'
            && str_ends_with($m->ctaUrl(), '&tab=multifox'))->isNotEmpty())->toBeTrue()
        ->and(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(0);

    // Paula la vuelve a cargar y Contabilidad la aprueba: pasa a cuentas por pagar y se avisa al residente
    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/multifox", ['upload_token' => (string) Str::uuid()])->assertOk();
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$corteInvoice->id}/accounting", ['decision' => 'aprobar'])
        ->assertOk()->assertJsonPath('data.invoices.0.accounting_status', CorteInvoice::ACCOUNTING_APROBADA);

    $pago = \App\Http\Modules\Pagos\Models\PagoCuenta::first();
    expect($pago->corte_id)->toBe($corte->id)
        ->and((float) $pago->amount)->toBe(1500000.0)
        ->and(accountingMail('approved', $this->residente->email))->toBeTrue()
        ->and($corte->history()->pluck('action')->all())->toContain('contabilidad_devuelta', 'contabilidad_aprobada');
});

test('a la orden se asocia la factura sin pedir el proveedor y pasa a cuentas por pagar con la aprobación de Contabilidad', function () {
    mockClaimUploads();
    $almacen = User::create(['name' => 'Almacen', 'email' => 'almacen@example.com', 'password' => 'secret']);
    $almacen->givePermissionTo(['ordenes.ver', 'ordenes.gestionar_almacen', 'proyectos.ver_todos']);
    $contador = User::create(['name' => 'Contador', 'email' => 'contador@example.com', 'password' => 'secret']);
    $contador->givePermissionTo(['ordenes.ver', 'ordenes.aprobar_contabilidad', 'correos.ordenes.aprobacion_contable', 'proyectos.ver_todos']);

    $orden = Orden::create([
        'code' => 'ORD-0002', 'description' => 'Escrituras', 'project_id' => $this->project->id, 'chapter' => 'Legal', 'activity' => 'Notaría',
        'status' => OrdenWorkflow::STATUS_PENDIENTE_FACTURA, 'current_step' => OrdenWorkflow::STEP_FACTURA,
        'storage_path' => 'tecnica/Ordenes/ORD-0002', 'created_by' => $this->residente->id, 'approved_at' => now()->subDay(),
    ]);
    // Factura de un proveedor que no está en el catálogo (solo nombre)
    $invoice = uploadInvoice(['invoice_number' => '336', 'contractor_id' => null, 'supplier_name' => 'NOTARIA 1', 'amount' => 420000]);

    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'orden', 'target_id' => $orden->id])
        ->assertOk();
    expect($orden->fresh()->status)->toBe(OrdenWorkflow::STATUS_PENDIENTE_ENTRADA);

    $entrada = fn () => $this->actingAs($almacen)->postJson("/api/v1/ordenes/{$orden->id}/documents", ['number' => 'EA-1', 'upload_token' => (string) Str::uuid()]);
    $entrada()->assertCreated()->assertJsonPath('data.status', OrdenWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE);
    expect(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(0)
        ->and(accountingMail('pending', 'contador@example.com'))->toBeTrue();

    // Devuelta: vuelve a la entrada de almacén
    $this->actingAs($contador)->postJson("/api/v1/ordenes/{$orden->id}/accounting", ['decision' => 'devolver', 'comment' => 'Entrada incompleta'])
        ->assertOk()->assertJsonPath('data.status', OrdenWorkflow::STATUS_PENDIENTE_ENTRADA);
    expect($orden->documents()->where('step', OrdenWorkflow::STEP_ENTRADA)->count())->toBe(0)
        ->and(accountingMail('returned', 'almacen@example.com'))->toBeTrue();

    $entrada()->assertCreated();
    $this->actingAs($contador)->postJson("/api/v1/ordenes/{$orden->id}/accounting", ['decision' => 'aprobar'])
        ->assertOk()->assertJsonPath('data.status', OrdenWorkflow::STATUS_COMPLETADA);

    $pago = \App\Http\Modules\Pagos\Models\PagoCuenta::first();
    expect($pago->orden_id)->toBe($orden->id)
        ->and($pago->supplier_name)->toBe('NOTARIA 1')
        ->and((float) $pago->amount)->toBe(420000.0);
});

test('al asociar solo se listan los cortes aprobados sin factura y las órdenes pendientes de factura', function () {
    $pendiente = makeCorte($this->residente);
    $facturado = makeCorte($this->residente, CorteWorkflow::STATUS_FACTURADO);
    makeCorte($this->residente, CorteWorkflow::STATUS_PENDIENTE_GERENCIA);
    $orden = fn (string $code, string $status, ?string $step) => Orden::create([
        'code' => $code, 'description' => 'x', 'project_id' => $this->project->id, 'chapter' => 'c', 'activity' => 'a',
        'status' => $status, 'current_step' => $step, 'created_by' => $this->residente->id,
    ]);
    $porFacturar = $orden('ORD-0010', OrdenWorkflow::STATUS_PENDIENTE_FACTURA, OrdenWorkflow::STEP_FACTURA);
    $orden('ORD-0011', OrdenWorkflow::STATUS_PENDIENTE_ENTRADA, OrdenWorkflow::STEP_ENTRADA);

    $factura = uploadInvoice();
    $targets = $this->actingAs($this->residente)->getJson("/api/v1/facturacion/targets?invoice={$factura->id}")->assertOk()->json('data');
    expect(collect($targets['cortes'])->pluck('id')->all())->toBe([$pendiente->id])
        ->and(collect($targets['ordenes'])->pluck('id')->all())->toBe([$porFacturar->id]);

    // Una factura inicial no se asocia a un corte que ya tiene factura
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$factura->id}/associate", ['target_type' => 'corte', 'target_id' => $facturado->id])
        ->assertStatus(422);

    // La nota crédito se lista contra cortes ya facturados; como cualquier documento, también contra órdenes
    $nota = uploadInvoice(['document_type' => 'nota_credito', 'invoice_number' => '12', 'related_document' => 'FE 335']);
    $targets = $this->actingAs($this->residente)->getJson("/api/v1/facturacion/targets?invoice={$nota->id}")->assertOk()->json('data');
    expect(collect($targets['cortes'])->pluck('id')->all())->toBe([$facturado->id])
        ->and(collect($targets['ordenes'])->pluck('id')->all())->toBe([$porFacturar->id]);
});

test('el reembolso es indirecto: no va a obra y pasa a cuentas por pagar con la aprobación contable', function () {
    \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'facturacion.aprobar_indirecto', 'guard_name' => 'web']);
    $analista = makeUser();
    $analista->givePermissionTo('facturacion.aprobar_indirecto');

    $invoice = uploadInvoice(['document_type' => 'reembolso', 'invoice_number' => '12', 'amount' => 500]);
    expect($invoice->documentNumber())->toBe('RE 12')
        ->and($invoice->status)->toBe(FacturacionInvoice::STATUS_PENDIENTE_CONTABLE)
        ->and($invoice->amount)->toBeNull();

    // No queda pendiente de obra ni se asocia a un corte
    $corte = makeCorte($this->residente);
    $this->actingAs($this->residente)->getJson('/api/v1/facturacion?scope=pending')->assertOk()->assertJsonPath('counts.pending', 0);
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])
        ->assertStatus(422);
    expect($corte->fresh()->status)->not->toBe(CorteWorkflow::STATUS_FACTURADO);

    $this->actingAs($analista)->postJson("/api/v1/facturacion/{$invoice->id}/approve-indirecto", ['amount' => 250000])->assertOk();
    $cuenta = \App\Http\Modules\Pagos\Models\PagoCuenta::first();
    expect($invoice->fresh()->status)->toBe(FacturacionInvoice::STATUS_PROCESADA)
        ->and($cuenta->document_number)->toBe('RE 12')
        ->and($cuenta->frente)->toBe('INDIRECTOS')
        ->and($cuenta->concept)->toStartWith('Reembolso')
        ->and((float) $cuenta->amount)->toBe(250000.0);
});

test('la cotización se radica como anticipo del contrato y otra factura lo legaliza', function () {
    config(['anticipos.stage_emails' => ['director_obra' => ['director@example.com']], 'anticipos.monitor' => []]);
    $this->residente->givePermissionTo(['anticipos.ver', 'anticipos.crear']);
    $contract = \App\Http\Modules\Contratacion\Models\ContratacionContract::create([
        'project_id' => $this->project->id, 'contract_code' => '2759', 'consecutive' => '8', 'contractor_id' => $this->contractor->id,
        'contractor_name' => 'INVALGO - M.O', 'object' => 'Fundación', 'status' => 'En ejecución', 's3_path' => 'tecnica/Contratos/INVALGO',
    ]);
    $otroProveedor = FtraContractor::create(['name' => 'OTRO SAS', 'nit' => '901']);
    \App\Http\Modules\Contratacion\Models\ContratacionContract::create([
        'project_id' => $this->project->id, 'contract_code' => '2760', 'consecutive' => '9', 'contractor_id' => $otroProveedor->id,
        'contractor_name' => 'OTRO', 'object' => 'X', 'status' => 'En ejecución', 's3_path' => 'tecnica/Contratos/OTRO',
    ]);
    makeCorte($this->residente);

    $invoice = uploadInvoice(['document_type' => 'cotizacion', 'invoice_number' => '88', 'amount' => null]);
    expect($invoice->documentNumber())->toBe('COT 88');

    // Contratos solo del proveedor (o sin proveedor); la cotización también puede ir a sus cortes
    $targets = $this->actingAs($this->residente)->getJson("/api/v1/facturacion/targets?invoice={$invoice->id}")->assertOk()->json('data');
    expect(collect($targets['cortes'])->pluck('id')->all())->toBe([Corte::first()->id])
        ->and(collect($targets['contratos'])->pluck('id')->all())->toBe([$contract->id]);

    // Como en los cortes, al asociar no se pide el valor: lo indica Contabilidad al aprobar el anticipo
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'anticipo', 'target_id' => $contract->id, 'comment' => 'Anticipo 30%'])
        ->assertOk()
        ->assertJsonPath('data.status', FacturacionInvoice::STATUS_PROCESADA)
        ->assertJsonPath('data.target.type', 'anticipo');

    $anticipo = \App\Http\Modules\Anticipos\Models\Anticipo::first();
    expect($anticipo->contract_id)->toBe($contract->id)
        ->and($anticipo->contractor_id)->toBe($this->contractor->id)
        ->and($anticipo->document_number)->toBe('COT 88')
        ->and($anticipo->amount)->toBeNull()
        ->and($anticipo->status)->toBe(\App\Http\Modules\Anticipos\Service\AnticipoWorkflow::STATUS_PENDIENTE_DIRECTOR)
        ->and($anticipo->file_path)->toStartWith('tecnica/Contratos/INVALGO/')
        ->and($invoice->fresh()->anticipo_id)->toBe($anticipo->id);

    // La factura del proveedor legaliza el anticipo ya radicado: no crea otro anticipo ni otra cuenta por pagar
    $factura = uploadInvoice(['invoice_number' => '90', 'amount' => 5000000]);
    $targets = $this->actingAs($this->residente)->getJson("/api/v1/facturacion/targets?invoice={$factura->id}")->assertOk()->json('data');
    expect(collect($targets['anticipos'])->pluck('id')->all())->toBe([$anticipo->id])
        ->and(collect($targets['contratos'])->pluck('id')->all())->toBe([$contract->id]);

    // Solo quien radicó el anticipo lo legaliza
    $otroResidente = makeUser();
    $otroResidente->givePermissionTo($this->residente->getAllPermissions());
    $this->actingAs($otroResidente)
        ->postJson("/api/v1/facturacion/{$factura->id}/associate", ['target_type' => 'legalizacion_anticipo', 'target_id' => $anticipo->id])
        ->assertStatus(422);
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$factura->id}/associate", ['target_type' => 'legalizacion_anticipo', 'target_id' => $anticipo->id, 'comment' => 'Legaliza 30%'])
        ->assertOk()
        ->assertJsonPath('data.target.type', 'legalizacion_anticipo')
        ->assertJsonPath('data.target.code', $anticipo->code);

    expect(\App\Http\Modules\Anticipos\Models\Anticipo::count())->toBe(1)
        ->and($anticipo->fresh()->status)->toBe(\App\Http\Modules\Anticipos\Service\AnticipoWorkflow::STATUS_PENDIENTE_DIRECTOR)
        ->and(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(0)
        ->and($factura->fresh()->anticipo_id)->toBe($anticipo->id)
        ->and($anticipo->history()->where('action', 'legalizado')->first()->file_path)->toStartWith($anticipo->storage_path . '/Legalizacion/');

    $this->actingAs($this->residente)->getJson("/api/v1/anticipos/{$anticipo->id}")->assertOk()
        ->assertJsonPath('data.legalizaciones.0.id', $factura->id)
        ->assertJsonPath('data.legalizaciones.0.document_number', 'FE 90');

    // Legalizar tampoco pide el valor
    $sinValor = uploadInvoice(['invoice_number' => '92', 'amount' => null]);
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$sinValor->id}/associate", ['target_type' => 'legalizacion_anticipo', 'target_id' => $anticipo->id])
        ->assertOk();
    expect($sinValor->fresh()->amount)->toBeNull();

    // Contabilidad indica el valor al aprobar el anticipo (sin él no lo aprueba) y queda también en la factura
    $contador = makeUser();
    $contador->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'anticipos.aprobar_contabilidad', 'guard_name' => 'web']));
    $contador->givePermissionTo(['anticipos.ver', \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'proyectos.ver_todos', 'guard_name' => 'web'])]);
    $anticipo->update(['status' => \App\Http\Modules\Anticipos\Service\AnticipoWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE, 'current_stage' => null]);
    $this->actingAs($contador)->postJson("/api/v1/anticipos/{$anticipo->id}/accounting", ['decision' => 'aprobar'])->assertStatus(422);
    $this->actingAs($contador)->postJson("/api/v1/anticipos/{$anticipo->id}/accounting", ['decision' => 'aprobar', 'amount' => 5000000])->assertOk();
    expect((float) $anticipo->fresh()->amount)->toBe(5000000.0)
        ->and((float) $invoice->fresh()->amount)->toBe(5000000.0);

    // Una factura (no solo la cotización) también puede radicarse como anticipo nuevo
    $otra = uploadInvoice(['invoice_number' => '91', 'amount' => 1000000]);
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$otra->id}/associate", ['target_type' => 'anticipo', 'target_id' => $contract->id])
        ->assertOk()->assertJsonPath('data.target.type', 'anticipo');
    expect(\App\Http\Modules\Anticipos\Models\Anticipo::count())->toBe(2);
});

test('el indirecto se carga sin valor y pasa a cuentas por pagar cuando el analista contable lo aprueba con el valor', function () {
    \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'facturacion.aprobar_indirecto', 'guard_name' => 'web']);
    $analista = makeUser();
    $analista->givePermissionTo('facturacion.aprobar_indirecto');

    // El valor no se pide (ni se guarda) al cargarlo
    $invoice = uploadInvoice(['document_type' => 'indirecto', 'invoice_number' => '901', 'amount' => 123, 'observation' => 'Papelería oficina']);
    expect($invoice->status)->toBe(FacturacionInvoice::STATUS_PENDIENTE_CONTABLE)
        ->and($invoice->amount)->toBeNull()
        ->and(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(0);

    // No aparece en las pendientes de obra ni se puede asociar a un corte
    $corte = makeCorte($this->residente);
    $this->actingAs($this->residente)->getJson('/api/v1/facturacion?scope=pending')->assertOk()->assertJsonPath('counts.pending', 0);
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])
        ->assertStatus(422);

    // Solo el analista contable lo aprueba, y con el valor
    $this->actingAs($this->contabilidad)->postJson("/api/v1/facturacion/{$invoice->id}/approve-indirecto", ['amount' => 800000])->assertForbidden();
    $this->actingAs($analista)->getJson('/api/v1/facturacion?scope=indirectos')->assertOk()
        ->assertJsonPath('counts.indirectos', 1)
        ->assertJsonPath('data.data.0.can_approve_indirecto', true);
    $this->actingAs($analista)->postJson("/api/v1/facturacion/{$invoice->id}/approve-indirecto", [])->assertStatus(422)->assertJsonValidationErrors('amount');
    $this->actingAs($analista)->postJson("/api/v1/facturacion/{$invoice->id}/approve-indirecto", ['amount' => 800000])->assertOk();

    $invoice->refresh();
    $cuenta = \App\Http\Modules\Pagos\Models\PagoCuenta::first();
    expect($invoice->status)->toBe(FacturacionInvoice::STATUS_PROCESADA)
        ->and((float) $invoice->amount)->toBe(800000.0)
        ->and($invoice->target_type)->toBe(FacturacionInvoice::TARGET_PAGOS)
        ->and($invoice->pago_cuenta_id)->toBe($cuenta->id)
        ->and($cuenta->source_type)->toBe(\App\Http\Modules\Pagos\Models\PagoCuenta::SOURCE_INDIRECTO)
        ->and($cuenta->source_id)->toBe($invoice->id)
        ->and($cuenta->frente)->toBe('INDIRECTOS')
        ->and($cuenta->document_number)->toBe('IND 901')
        ->and((float) $cuenta->amount)->toBe(800000.0)
        ->and($cuenta->supplier_name)->toBe('INVALGO SAS')
        ->and($cuenta->status)->toBe('pendiente');

    // No se aprueba dos veces ni se elimina desde facturas del mes
    $this->actingAs($analista)->postJson("/api/v1/facturacion/{$invoice->id}/approve-indirecto", ['amount' => 1])->assertStatus(422);
    $this->actingAs($this->contabilidad)->deleteJson("/api/v1/facturacion/{$invoice->id}")->assertStatus(422);
});

test('la orden ERP marcada para pago pasa de una vez a cuentas por pagar y la entrada solo se legaliza', function () {
    mockClaimUploads();
    $almacen = User::create(['name' => 'Almacen', 'email' => 'almacen@example.com', 'password' => 'secret']);
    $almacen->givePermissionTo(['ordenes.ver', 'ordenes.gestionar_almacen', 'proyectos.ver_todos']);
    $contador = User::create(['name' => 'Contador', 'email' => 'contador@example.com', 'password' => 'secret']);
    $contador->givePermissionTo(['ordenes.ver', 'ordenes.aprobar_contabilidad', 'proyectos.ver_todos']);

    $orden = Orden::create([
        'code' => 'ORD-0003', 'description' => 'Acero', 'project_id' => $this->project->id, 'chapter' => 'Estructura', 'activity' => 'Acero',
        'status' => OrdenWorkflow::STATUS_PENDIENTE_ERP, 'current_step' => OrdenWorkflow::STEP_ORDEN_ERP,
        'storage_path' => 'tecnica/Ordenes/ORD-0003', 'created_by' => $this->residente->id, 'approved_at' => now()->subDay(),
    ]);
    $erp = fn (array $extra) => $this->actingAs($almacen)->postJson("/api/v1/ordenes/{$orden->id}/documents", ['number' => 'OC-77', 'upload_token' => (string) Str::uuid(), ...$extra]);

    // Exige valor y proveedor
    $erp(['paid_in_advance' => true])->assertStatus(422);
    expect($orden->fresh()->current_step)->toBe(OrdenWorkflow::STEP_ORDEN_ERP);

    $erp(['paid_in_advance' => true, 'amount' => 990000, 'contractor_id' => $this->contractor->id])
        ->assertCreated()
        ->assertJsonPath('data.status', OrdenWorkflow::STATUS_PENDIENTE_FACTURA)
        ->assertJsonPath('data.paid_in_advance', true);

    $pago = \App\Http\Modules\Pagos\Models\PagoCuenta::first();
    expect($pago->orden_id)->toBe($orden->id)
        ->and((float) $pago->amount)->toBe(990000.0)
        ->and($pago->supplier_name)->toBe('INVALGO SAS')
        ->and($pago->document_number)->toBe('OC-77')
        ->and($orden->history()->pluck('action')->all())->toContain('pago_anticipado');

    // Sigue el flujo: factura, entrada y Contabilidad legaliza sin crear otra cuenta por pagar (ni pedir el valor)
    $invoice = uploadInvoice(['invoice_number' => '337', 'amount' => null]);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'orden', 'target_id' => $orden->id])->assertOk();
    $this->actingAs($almacen)->postJson("/api/v1/ordenes/{$orden->id}/documents", ['number' => 'EA-9', 'upload_token' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('data.status', OrdenWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE);
    $this->actingAs($contador)->postJson("/api/v1/ordenes/{$orden->id}/accounting", ['decision' => 'aprobar'])
        ->assertOk()->assertJsonPath('data.status', OrdenWorkflow::STATUS_COMPLETADA);

    expect(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(1)
        ->and($orden->history()->where('action', 'contabilidad_aprobada')->value('comment'))->toContain('Legalizada');
});

test('un corte cuya factura se anuló con nota crédito vuelve a admitir una factura nueva', function () {
    mockClaimUploads();
    $corte = makeCorte($this->residente);

    $fe = uploadInvoice(['invoice_number' => '131']);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$fe->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertOk();

    // Con la factura vigente no se lista ni acepta otra factura inicial
    $nueva = uploadInvoice(['invoice_number' => '140']);
    $targets = $this->actingAs($this->residente)->getJson("/api/v1/facturacion/targets?invoice={$nueva->id}")->assertOk()->json('data');
    expect(collect($targets['cortes'])->pluck('id')->all())->not->toContain($corte->id);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$nueva->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertStatus(422);

    // La nota crédito anula la FE 131
    $nc = uploadInvoice(['document_type' => 'nota_credito', 'invoice_number' => '3131', 'related_document' => 'FE 131']);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$nc->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertOk();

    // Ya aparece y acepta la factura nueva
    $targets = $this->actingAs($this->residente)->getJson("/api/v1/facturacion/targets?invoice={$nueva->id}")->assertOk()->json('data');
    expect(collect($targets['cortes'])->pluck('id')->all())->toContain($corte->id);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$nueva->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertOk();
    expect($corte->invoices()->count())->toBe(3);

    // Con la nueva vigente, otra factura inicial ya no entra
    $otra = uploadInvoice(['invoice_number' => '150']);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$otra->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertStatus(422);
});

test('quitar una factura mal asociada a una orden con entrada la deja otra vez esperando factura', function () {
    mockClaimUploads();
    // Deshacer en la orden exige también ordenes.eliminar (igual que cortes.eliminar para los cortes)
    \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'ordenes.eliminar', 'guard_name' => 'web']);
    $this->contabilidad->givePermissionTo(['facturacion.eliminar', 'ordenes.eliminar']);
    $almacen = User::create(['name' => 'Almacen', 'email' => 'almacen@example.com', 'password' => 'secret']);
    $almacen->givePermissionTo(['ordenes.ver', 'ordenes.gestionar_almacen', 'proyectos.ver_todos']);
    $orden = Orden::create([
        'code' => 'ORD-0020', 'description' => 'Pintura', 'project_id' => $this->project->id, 'chapter' => 'Acabados', 'activity' => 'Pintura',
        'status' => OrdenWorkflow::STATUS_PENDIENTE_FACTURA, 'current_step' => OrdenWorkflow::STEP_FACTURA,
        'storage_path' => 'tecnica/Ordenes/ORD-0020', 'created_by' => $this->residente->id, 'approved_at' => now()->subDay(),
    ]);
    $fe = uploadInvoice(['invoice_number' => '777']);
    $this->actingAs($this->residente)->postJson("/api/v1/facturacion/{$fe->id}/associate", ['target_type' => 'orden', 'target_id' => $orden->id])->assertOk();
    $this->actingAs($almacen)->postJson("/api/v1/ordenes/{$orden->id}/documents", ['number' => 'EA-1', 'upload_token' => (string) Str::uuid()])->assertCreated();

    $this->actingAs($this->contabilidad)->deleteJson("/api/v1/facturacion/{$fe->id}", ['reason' => 'Factura de otro proveedor'])->assertOk();

    $orden->refresh();
    expect($orden->status)->toBe(OrdenWorkflow::STATUS_PENDIENTE_FACTURA)
        ->and($orden->documents()->whereIn('step', [OrdenWorkflow::STEP_FACTURA, OrdenWorkflow::STEP_ENTRADA])->count())->toBe(0);
});

test('la nota crédito y la factura que anula no piden Multifox; la factura nueva sí', function () {
    mockClaimUploads();
    Permission::firstOrCreate(['name' => 'cortes.multifox', 'guard_name' => 'web']);
    $paula = User::create(['name' => 'Paula', 'email' => 'paula@example.com', 'password' => 'secret']);
    $paula->givePermissionTo(['cortes.ver', 'cortes.multifox', 'proyectos.ver_todos']);
    $contador = User::create(['name' => 'Contador', 'email' => 'contador@example.com', 'password' => 'secret']);
    $contador->givePermissionTo(['cortes.ver', 'cortes.aprobar_contabilidad', 'correos.cortes.aprobacion_contable', 'proyectos.ver_todos']);
    $corte = makeCorte($this->residente);
    $associate = fn ($invoice) => $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertOk();

    // FE 131 asociada: espera Multifox
    $associate(uploadInvoice(['invoice_number' => '131']));
    $fe = CorteInvoice::where('invoice_number', 'FE 131')->first();
    expect($fe->requiresMultifox())->toBeTrue();

    // NC 3131 anula la FE 131 antes de Multifox: ninguna de las dos se carga en Multifox
    $associate(uploadInvoice(['document_type' => 'nota_credito', 'invoice_number' => '3131', 'related_document' => 'FE 131', 'amount' => 1500000]));
    $nc = CorteInvoice::where('document_type', CorteInvoice::TYPE_NOTA_CREDITO)->first();
    // Se aplica de una vez: sin Multifox ni aprobación de Contabilidad
    expect($nc->accounting_status)->toBe(CorteInvoice::ACCOUNTING_APROBADA)
        ->and($fe->fresh()->accounting_status)->toBe(CorteInvoice::ACCOUNTING_ANULADA)
        ->and(accountingMail('pending', 'contador@example.com'))->toBeFalse();
    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$nc->id}/multifox", ['upload_token' => (string) Str::uuid()])->assertStatus(422);
    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$fe->id}/multifox", ['upload_token' => (string) Str::uuid()])->assertStatus(422);
    $this->actingAs($paula)->getJson('/api/v1/cortes?scope=multifox')->assertOk()->assertJsonPath('counts.multifox', 0);

    // Contabilidad no la revisa y no crea nada en cuentas por pagar (la FE 131 nunca llegó allí)
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$nc->id}/accounting", ['decision' => 'aprobar'])->assertStatus(422);
    expect(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(0);

    // La factura nueva sí pasa por Multifox
    $associate(uploadInvoice(['invoice_number' => '140']));
    $nueva = CorteInvoice::where('invoice_number', 'FE 140')->first();
    expect($nueva->requiresMultifox())->toBeTrue();
    $this->actingAs($paula)->getJson('/api/v1/cortes?scope=multifox')->assertOk()->assertJsonPath('counts.multifox', 1);
    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$nueva->id}/multifox", ['upload_token' => (string) Str::uuid()])->assertOk();
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$nueva->id}/accounting", ['decision' => 'aprobar'])->assertOk();
    expect(\App\Http\Modules\Pagos\Models\PagoCuenta::pluck('document_number')->all())->toBe(['FE 140']);
});

test('la nota crédito de una factura ya en cuentas por pagar se aplica al asociarla: la anula o descuenta', function () {
    mockClaimUploads();
    Permission::firstOrCreate(['name' => 'cortes.multifox', 'guard_name' => 'web']);
    $paula = User::create(['name' => 'Paula', 'email' => 'paula@example.com', 'password' => 'secret']);
    $paula->givePermissionTo(['cortes.ver', 'cortes.multifox', 'proyectos.ver_todos']);
    $contador = User::create(['name' => 'Contador', 'email' => 'contador@example.com', 'password' => 'secret']);
    $contador->givePermissionTo(['cortes.ver', 'cortes.aprobar_contabilidad', 'proyectos.ver_todos']);
    $corte = makeCorte($this->residente);
    $associate = fn ($invoice) => $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$invoice->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertOk();

    $associate(uploadInvoice(['invoice_number' => '131', 'amount' => 2000000]));
    $fe = CorteInvoice::first();
    $this->actingAs($paula)->postJson("/api/v1/cortes/invoices/{$fe->id}/multifox", ['upload_token' => (string) Str::uuid()])->assertOk();
    $this->actingAs($contador)->postJson("/api/v1/cortes/invoices/{$fe->id}/accounting", ['decision' => 'aprobar'])->assertOk();

    $pago = \App\Http\Modules\Pagos\Models\PagoCuenta::first();

    // NC parcial con valor: descuenta y la cuenta sigue vigente
    $associate(uploadInvoice(['document_type' => 'nota_credito', 'invoice_number' => '3130', 'related_document' => 'FE 131', 'amount' => 500000]));
    $pago->refresh();
    expect((float) $pago->adjustments)->toBe(500000.0)
        ->and($pago->status)->toBe('pendiente')
        ->and(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(1);

    // NC sin valor: anula el saldo completo; la FE ya aprobada conserva su estado y no se crea otra cuenta
    $associate(uploadInvoice(['document_type' => 'nota_credito', 'invoice_number' => '3131', 'related_document' => 'FE 131', 'amount' => null]));
    $nc = CorteInvoice::where('invoice_number', 'NC 3131')->first();
    $pago->refresh();
    expect($fe->fresh()->accounting_status)->toBe(CorteInvoice::ACCOUNTING_APROBADA)
        ->and($nc->accounting_status)->toBe(CorteInvoice::ACCOUNTING_APROBADA)
        ->and((float) $nc->amount)->toBe(1500000.0)
        ->and((float) $pago->adjustments)->toBe(2000000.0)
        ->and($pago->status)->toBe('anulada')
        ->and(\App\Http\Modules\Pagos\Models\PagoCuenta::count())->toBe(1);
});

test('quien elimina facturas de cortes puede volver a asociar la factura corregida a un corte que no radicó', function () {
    \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'cortes.eliminar', 'guard_name' => 'web']);
    $paula = makeUser();
    \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'cortes.ver_todos', 'guard_name' => 'web']);
    $paula->givePermissionTo(['cortes.ver', 'cortes.ver_todos', 'cortes.eliminar', 'proyectos.ver_todos']);
    $otro = makeUser();
    $otro->givePermissionTo(['cortes.ver', 'cortes.ver_todos', 'cortes.crear', 'proyectos.ver_todos']);

    // Corte del residente con la factura FE 335 asociada y luego eliminada por error en valores
    $corte = makeCorte($this->residente);
    $factura = uploadInvoice();
    $this->actingAs($this->residente)
        ->postJson("/api/v1/facturacion/{$factura->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertOk();
    $this->actingAs($paula)->deleteJson('/api/v1/cortes/invoices/' . CorteInvoice::first()->id, ['reason' => 'Inconsistencia en valores'])
        ->assertOk()->assertJsonPath('data.status', CorteWorkflow::STATUS_APROBADO);
    expect($factura->fresh()->status)->toBe(FacturacionInvoice::STATUS_PENDIENTE);

    // Paula ve el botón en el corte y el corte en Facturas del mes; otro residente no
    $this->actingAs($paula)->getJson("/api/v1/cortes/{$corte->id}")->assertOk()->assertJsonPath('data.can_associate_invoice', true);
    $this->actingAs($otro)->getJson("/api/v1/cortes/{$corte->id}")->assertOk()->assertJsonPath('data.can_associate_invoice', false);
    $targets = $this->actingAs($paula)->getJson("/api/v1/facturacion/targets?invoice={$factura->id}")->assertOk()->json('data');
    expect(collect($targets['cortes'])->pluck('id')->all())->toBe([$corte->id]);
    $this->actingAs($otro)
        ->postJson("/api/v1/facturacion/{$factura->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertStatus(422);

    // Se vuelve a asociar con el mismo número (la eliminada no lo bloquea)
    $this->actingAs($paula)
        ->postJson("/api/v1/facturacion/{$factura->id}/associate", ['target_type' => 'corte', 'target_id' => $corte->id])->assertOk();
    expect($corte->fresh()->status)->toBe(CorteWorkflow::STATUS_FACTURADO)
        ->and(CorteInvoice::where('corte_id', $corte->id)->count())->toBe(1)
        ->and(CorteInvoice::withTrashed()->where('corte_id', $corte->id)->count())->toBe(2);
});
