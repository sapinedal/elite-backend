<?php

namespace App\Http\Modules\Facturacion\Service;

use App\Http\Modules\Anticipos\Models\Anticipo;
use App\Http\Modules\Anticipos\Service\AnticipoService;
use App\Http\Modules\Anticipos\Service\AnticipoWorkflow;
use App\Http\Modules\Contratacion\Models\ContratacionContract;
use App\Http\Modules\Cortes\Models\Corte;
use App\Http\Modules\Cortes\Models\CorteInvoice;
use App\Http\Modules\Cortes\Service\CorteInvoiceService;
use App\Http\Modules\Cortes\Service\CorteStorageService;
use App\Http\Modules\Cortes\Service\CorteWorkflow;
use App\Http\Modules\CuentasCobro\Models\CuentaCobro;
use App\Http\Modules\CuentasCobro\Models\CuentaCobroDocument;
use App\Http\Modules\CuentasCobro\Service\CuentaCobroService;
use App\Http\Modules\CuentasCobro\Service\CuentaCobroStorageService;
use App\Http\Modules\CuentasCobro\Service\CuentaCobroWorkflow;
use App\Http\Modules\Facturacion\Models\FacturacionInvoice;
use App\Http\Modules\Facturacion\Models\FacturacionInvoiceSupport;
use App\Http\Modules\Ftra\Models\FtraContractor;
use App\Http\Modules\Ordenes\Models\Orden;
use App\Http\Modules\Ordenes\Models\OrdenDocument;
use App\Http\Modules\Ordenes\Service\OrdenService;
use App\Http\Modules\Ordenes\Service\OrdenStorageService;
use App\Http\Modules\Ordenes\Service\OrdenWorkflow;
use App\Http\Modules\Pagos\Service\PagoService;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Facturas del mes:
 *
 *   Contabilidad carga la factura (carpeta del mes) -> Pendiente de obra
 *   El residente la asocia a su corte aprobado o a su orden pendiente de factura y adjunta los soportes -> Procesada por obra
 *
 * Al asociarla se registra en el corte (pasa a Facturado y se avisa para Multifox) o en la orden (avanza a
 * Entrada de almacén). Contabilidad ve en el panel qué residente tiene cortes u órdenes esperando factura.
 *
 * La cotización no va a un corte ni a una orden: el residente la radica como anticipo de un contrato (queda
 * pendiente del Director de Obra en el flujo de anticipos).
 *
 * La cuenta de cobro directa (con frente) también recibe su factura aquí, después del cargue ERP.
 *
 * El indirecto no pasa por obra: se carga sin valor (Pendiente aprobación contable) y el analista contable
 * (facturacion.aprobar_indirecto) lo aprueba registrando el valor: queda procesado y pasa a cuentas por pagar.
 */
class FacturacionService
{
    public const PERMISSION_MANAGE = 'cortes.facturar'; // Contabilidad: carga facturas y ve el panel
    public const PERMISSION_APPROVE_INDIRECTO = 'facturacion.aprobar_indirecto'; // Analista contable: valor del indirecto

    // Pestañas del listado
    public const SCOPE_PENDING = 'pending';
    public const SCOPE_PROCESSED = 'processed';
    public const SCOPE_INDIRECTOS = 'indirectos'; // Indirectos esperando la aprobación del analista contable
    public const SCOPE_ALL = 'all';

    public function __construct(
        protected FacturacionStorageService $storage,
        protected CorteInvoiceService $corteInvoices,
        protected OrdenService $ordenes,
        protected CorteStorageService $corteStorage,
        protected OrdenStorageService $ordenStorage,
        protected AnticipoService $anticipos,
        protected PagoService $pagos,
        protected CuentaCobroService $cuentasCobro,
        protected CuentaCobroStorageService $cuentaCobroStorage,
    ) {
    }

    public function canManage(User $user): bool
    {
        return $user->can(self::PERMISSION_MANAGE);
    }

    /**
     * Residentes: quienes radican cortes, órdenes o anticipos asocian las facturas a los suyos.
     */
    public function canAssociate(User $user): bool
    {
        return $user->can('cortes.crear') || $user->can('cortes.eliminar') || $user->can('ordenes.crear') || $user->can('anticipos.crear') || $user->can('cuentas_cobro.crear');
    }

    public function canApproveIndirecto(User $user): bool
    {
        return $user->can(self::PERMISSION_APPROVE_INDIRECTO);
    }

    /**
     * Contabilidad ve todo; el residente ve las pendientes (para encontrar las suyas) y las que él procesó.
     */
    public function canView(FacturacionInvoice $invoice, User $user): bool
    {
        return $this->canManage($user)
            || ($invoice->status === FacturacionInvoice::STATUS_PENDIENTE_CONTABLE && $this->canApproveIndirecto($user))
            || ($this->canAssociate($user) && ($invoice->status === FacturacionInvoice::STATUS_PENDIENTE || $invoice->processed_by === $user->id));
    }

    public function catalogs(User $user): array
    {
        $current = now()->startOfMonth();
        $periods = FacturacionInvoice::query()->distinct()->orderByDesc('period')->pluck('period')
            ->map(fn ($period) => Carbon::parse($period)->startOfMonth())
            ->push($current)
            ->unique(fn (Carbon $period) => $period->format('Y-m'))
            ->sortByDesc(fn (Carbon $period) => $period->format('Y-m'))
            ->values();

        return [
            'periods' => $periods->map(fn (Carbon $period) => [
                'value' => $period->format('Y-m'),
                'label' => FacturacionStorageService::monthLabel($period),
            ]),
            'current_period' => $current->format('Y-m'),
            'contractors' => FtraContractor::where('is_active', true)->orderBy('name')->get(['id', 'name', 'nit']),
            'document_types' => collect(FacturacionInvoice::DOCUMENT_TYPES)
                ->map(fn (array $type, string $key) => ['key' => $key, 'label' => $type['label'], 'prefix' => $type['prefix']])
                ->values(),
            'statuses' => collect(FacturacionInvoice::STATUS_LABELS)
                ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
                ->values(),
            'max_upload_mb' => config('facturacion.max_upload_mb'),
            's3_root' => trim(config('facturacion.s3_root'), '/'),
            'can_manage' => $this->canManage($user),
            'can_associate' => $this->canAssociate($user),
            'can_approve_indirecto' => $this->canApproveIndirecto($user),
        ];
    }

    /**
     * Listado paginado. El residente que no es de Contabilidad solo ve pendientes y lo que él procesó.
     */
    public function list(User $user, string $scope, array $filters = []): array
    {
        $query = $this->scopedQuery($user, $scope)
            ->with(['contractor:id,name,nit', 'uploader:id,name', 'processor:id,name', 'corte:id,code,contract_id', 'corte.contract:id,contract_code', 'orden:id,code', 'anticipo:id,code,contract_id', 'anticipo.contract:id,contract_code', 'cuentaCobro:id,code,tipo_id', 'cuentaCobro.tipo:id,name', 'pagoCuenta:id,status', 'supports']);

        if (!empty($filters['period'])) {
            $query->whereDate('period', $this->parsePeriod($filters['period']));
        }
        if (!empty($filters['search'])) {
            $search = '%' . $filters['search'] . '%';
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'ilike', $search)
                  ->orWhere('supplier_name', 'ilike', $search)
                  ->orWhere('file_name', 'ilike', $search)
                  ->orWhereHas('contractor', fn ($sub) => $sub->where('name', 'ilike', $search)->orWhere('nit', 'ilike', $search));
            });
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
        $suggested = $this->suggestedContractorIds($user);

        $page = $query->orderBy('status')->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (FacturacionInvoice $invoice) => $this->present($invoice, $user, $suggested));

        return [
            'page' => $page,
            'counts' => [
                self::SCOPE_PENDING => $this->scopedQuery($user, self::SCOPE_PENDING)->count(),
                self::SCOPE_INDIRECTOS => $this->scopedQuery($user, self::SCOPE_INDIRECTOS)->count(),
                // Pendientes del residente: las de proveedores con cortes suyos esperando factura
                'suggested' => $suggested->isEmpty() ? 0 : $this->scopedQuery($user, self::SCOPE_PENDING)->whereIn('contractor_id', $suggested)->count(),
            ],
        ];
    }

    protected function scopedQuery(User $user, string $scope): Builder
    {
        $query = FacturacionInvoice::query();

        if ($scope === self::SCOPE_PENDING) {
            return $query->where('status', FacturacionInvoice::STATUS_PENDIENTE);
        }
        if ($scope === self::SCOPE_PROCESSED) {
            $query->where('status', FacturacionInvoice::STATUS_PROCESADA);
        }
        if ($scope === self::SCOPE_INDIRECTOS) {
            $query->where('status', FacturacionInvoice::STATUS_PENDIENTE_CONTABLE);

            return $this->canManage($user) || $this->canApproveIndirecto($user) ? $query : $query->whereRaw('1 = 0');
        }

        return $this->canManage($user)
            ? $query
            : $query->where(fn ($q) => $q->where('status', FacturacionInvoice::STATUS_PENDIENTE)->orWhere('processed_by', $user->id));
    }

    public function get(FacturacionInvoice $invoice, User $user): array
    {
        $invoice->load(['contractor:id,name,nit', 'uploader:id,name', 'processor:id,name', 'corte:id,code,contract_id', 'corte.contract:id,contract_code', 'orden:id,code', 'anticipo:id,code,contract_id', 'anticipo.contract:id,contract_code', 'cuentaCobro:id,code,tipo_id', 'cuentaCobro.tipo:id,name', 'pagoCuenta:id,status', 'supports.uploader:id,name']);

        return $this->present($invoice, $user, $this->suggestedContractorIds($user));
    }

    /**
     * Contabilidad carga una factura ya subida a S3: queda en la carpeta del mes, pendiente de obra.
     * El indirecto no espera a obra: se carga sin valor y queda pendiente de la aprobación del analista contable.
     */
    public function create(array $data, User $user): FacturacionInvoice
    {
        $period = $this->parsePeriod($data['period']);
        $contractor = !empty($data['contractor_id']) ? FtraContractor::find($data['contractor_id']) : null;
        $affectsAnother = FacturacionInvoice::requiresRelatedDocument($data['document_type']);

        $file = $this->storage->claimInvoiceFile($data['upload_token'], $user, $period);

        $fields = [
            'period' => $period,
            'contractor_id' => $contractor?->id,
            'supplier_name' => trim($data['supplier_name'] ?? '') ?: ($contractor?->name ?? 'Sin proveedor'),
            'document_type' => $data['document_type'],
            'invoice_number' => trim($data['invoice_number']),
            'related_document' => $affectsAnother ? trim($data['related_document']) : null,
            // El valor del indirecto lo registra el analista contable al aprobarlo
            'amount' => FacturacionInvoice::isIndirecto($data['document_type']) ? null : ($data['amount'] ?? null),
            'observation' => isset($data['observation']) ? (trim($data['observation']) ?: null) : null,
            'uploaded_by' => $user->id,
            'status' => FacturacionInvoice::isIndirecto($data['document_type']) ? FacturacionInvoice::STATUS_PENDIENTE_CONTABLE : FacturacionInvoice::STATUS_PENDIENTE,
            ...$file,
        ];

        try {
            return FacturacionInvoice::create($fields);
        } catch (\Throwable $e) {
            // Sin registro no debe quedar el archivo en la carpeta del mes
            $this->storage->delete($file['file_path']);
            throw $e;
        }
    }

    /**
     * El analista contable aprueba el indirecto registrando su valor: queda procesado y pasa a cuentas por pagar
     * (frente de indirectos).
     */
    public function approveIndirecto(FacturacionInvoice $invoice, float $amount, ?string $comment, User $user): FacturacionInvoice
    {
        if (!$this->canApproveIndirecto($user)) {
            throw new InvalidArgumentException('Solo el analista contable puede aprobar los indirectos.');
        }
        if ($amount <= 0) {
            throw new InvalidArgumentException('Indica el valor del indirecto: con él pasa a cuentas por pagar.');
        }
        $comment = $comment !== null ? (trim($comment) ?: null) : null;

        return DB::transaction(function () use ($invoice, $amount, $comment, $user) {
            $invoice = FacturacionInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== FacturacionInvoice::STATUS_PENDIENTE_CONTABLE) {
                throw new InvalidArgumentException('Este indirecto no está pendiente de la aprobación contable.');
            }

            $invoice->update(['amount' => $amount]);
            $cuenta = $this->pagos->registerFromIndirecto($invoice, $user);
            $invoice->update([
                'status' => FacturacionInvoice::STATUS_PROCESADA,
                'target_type' => FacturacionInvoice::TARGET_PAGOS,
                'pago_cuenta_id' => $cuenta->id,
                'processed_comment' => $comment,
                'processed_by' => $user->id,
                'processed_at' => now(),
            ]);

            return $invoice;
        });
    }

    /**
     * Contabilidad corrige los datos de una factura mientras está pendiente. El archivo y el mes no cambian
     * (el archivo ya está en la carpeta del mes); si el mes está mal, se elimina y se vuelve a cargar.
     *
     * También puede pasarla a indirecto (o devolver un indirecto aún sin aprobar a un tipo de obra): como solo se
     * edita mientras está pendiente, no tiene corte, orden, anticipo, cuenta de cobro ni cuenta por pagar; cambia de
     * flujo: el indirecto queda Pendiente aprobación contable y sin valor (lo registra el analista al aprobarlo) y el
     * de obra vuelve a Pendiente de obra.
     */
    public function update(FacturacionInvoice $invoice, array $data, User $user): FacturacionInvoice
    {
        $this->assertPendingForManager($invoice, $user);
        $contractor = !empty($data['contractor_id']) ? FtraContractor::find($data['contractor_id']) : null;
        $affectsAnother = FacturacionInvoice::requiresRelatedDocument($data['document_type']);
        $isIndirecto = FacturacionInvoice::isIndirecto($data['document_type']);

        return DB::transaction(function () use ($invoice, $data, $user, $contractor, $affectsAnother, $isIndirecto) {
            // Obra pudo asociarla mientras Contabilidad la corregía
            $invoice = FacturacionInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $this->assertPendingForManager($invoice, $user);

            $fields = [
                'contractor_id' => $contractor?->id,
                'supplier_name' => trim($data['supplier_name'] ?? '') ?: ($contractor?->name ?? $invoice->supplier_name),
                'document_type' => $data['document_type'],
                'invoice_number' => trim($data['invoice_number']),
                'related_document' => $affectsAnother ? trim($data['related_document']) : null,
                'amount' => $isIndirecto ? null : ($data['amount'] ?? null),
                'observation' => isset($data['observation']) ? (trim($data['observation']) ?: null) : null,
            ];

            if ($isIndirecto !== FacturacionInvoice::isIndirecto($invoice->document_type)) {
                $fields += [
                    'status' => $isIndirecto ? FacturacionInvoice::STATUS_PENDIENTE_CONTABLE : FacturacionInvoice::STATUS_PENDIENTE,
                    // Pendiente no tiene asociaciones; se limpian por si quedó algún rastro de una liberación
                    'target_type' => null,
                    'corte_id' => null,
                    'orden_id' => null,
                    'corte_invoice_id' => null,
                    'orden_document_id' => null,
                    'anticipo_id' => null,
                    'cuenta_cobro_id' => null,
                    'pago_cuenta_id' => null,
                ];
            }

            $invoice->update($fields);

            return $invoice;
        });
    }

    /**
     * Contabilidad elimina una factura cargada por error (solo si obra aún no la procesó). Queda con soft delete y su
     * archivo pasa a la subcarpeta _Eliminadas del mes: se puede recuperar.
     */
    public function delete(FacturacionInvoice $invoice, User $user): void
    {
        $this->assertPendingForManager($invoice, $user);

        DB::transaction(function () use ($invoice) {
            $invoice = FacturacionInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (!in_array($invoice->status, [FacturacionInvoice::STATUS_PENDIENTE, FacturacionInvoice::STATUS_PENDIENTE_CONTABLE], true)) {
                throw new InvalidArgumentException('Obra ya procesó esta factura; no se puede eliminar.');
            }
            $invoice->delete();
        });

        $this->archiveFile($invoice);
    }

    /**
     * Mueve el archivo de la factura eliminada a _Eliminadas y deja la nueva ruta en el registro (eliminado).
     * Si el movimiento falla, la factura igual queda eliminada (el archivo sigue en la carpeta del mes).
     */
    public function archiveFile(FacturacionInvoice $invoice): void
    {
        try {
            $path = $this->storage->archive($invoice);
            FacturacionInvoice::withTrashed()->whereKey($invoice->id)->update(['file_path' => $path, 'file_name' => basename($path)]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function assertPendingForManager(FacturacionInvoice $invoice, User $user): void
    {
        if (!$this->canManage($user)) {
            throw new InvalidArgumentException('Solo Contabilidad puede modificar las facturas cargadas.');
        }
        if ($invoice->target_type === FacturacionInvoice::TARGET_PAGOS) {
            throw new InvalidArgumentException('Este indirecto ya está en cuentas por pagar; anúlalo desde allí si se cargó por error.');
        }
        if (!in_array($invoice->status, [FacturacionInvoice::STATUS_PENDIENTE, FacturacionInvoice::STATUS_PENDIENTE_CONTABLE], true)) {
            throw new InvalidArgumentException('Obra ya procesó esta factura; no se puede modificar.');
        }
    }

    /**
     * Cortes del residente que admiten la factura: con las tres aprobaciones y aún sin factura (Aprobado).
     * Las notas crédito y facturas de reemplazo afectan una factura anterior, así que van a cortes ya Facturados.
     */
    public static function corteStatusesFor(?string $documentType): array
    {
        return FacturacionInvoice::requiresRelatedDocument($documentType)
            ? [CorteWorkflow::STATUS_FACTURADO]
            : [CorteWorkflow::STATUS_APROBADO];
    }

    /**
     * El corte admite este documento: además de los estados, una factura nueva (no nota crédito ni reemplazo) va a un
     * corte Aprobado o a uno Facturado cuyas facturas ya se anularon todas con nota crédito.
     */
    public static function corteAccepts(Corte $corte, ?string $documentType): bool
    {
        if (in_array($corte->status, self::corteStatusesFor($documentType), true)) {
            return true;
        }

        return !FacturacionInvoice::requiresRelatedDocument($documentType)
            && $corte->status === CorteWorkflow::STATUS_FACTURADO
            && $corte->allInvoicesCredited();
    }

    /**
     * A qué puede asociar el residente: sus cortes con las tres aprobaciones y sus órdenes pendientes de factura;
     * la cotización, a los contratos de sus proyectos (se radica como anticipo).
     */
    public function targets(User $user, ?FacturacionInvoice $invoice = null): array
    {
        // Sus cortes; quien puede eliminar facturas de cortes ve también los de sus proyectos (para asociar la corregida)
        $cortes = Corte::query()
            ->when($user->can('cortes.eliminar'), fn ($q) => $q->accessibleBy($user), fn ($q) => $q->where('created_by', $user->id))
            // Una factura nueva también puede ir a un corte Facturado con sus facturas anuladas por nota crédito
            ->whereIn('status', array_unique([...self::corteStatusesFor($invoice?->document_type), CorteWorkflow::STATUS_FACTURADO]))
            ->with(['project:id,name', 'tower:id,name', 'contractor:id,name,nit', 'contract:id,contract_code'])
            ->with('invoices:id,corte_id,document_type,invoice_number,related_document')
            ->withCount('invoices')
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [CorteWorkflow::STATUS_APROBADO])
            ->orderByDesc('approved_at')
            ->get()
            ->filter(fn (Corte $corte) => self::corteAccepts($corte, $invoice?->document_type))
            ->values();

        // Órdenes esperando la factura del proveedor (sin factura cargada); cualquier documento sirve
        $ordenes = Orden::query()
            ->where('created_by', $user->id)
            ->where('status', OrdenWorkflow::STATUS_PENDIENTE_FACTURA)
            ->where('current_step', OrdenWorkflow::STEP_FACTURA)
            ->whereDoesntHave('documents', fn ($q) => $q->where('step', OrdenWorkflow::STEP_FACTURA))
            ->with(['project:id,name', 'tower:id,name'])
            ->orderByDesc('approved_at')
            ->get();

        // Cuentas de cobro directas del residente que ya pasaron el cargue ERP y esperan la factura
        $cuentasCobro = CuentaCobro::query()
            ->where('created_by', $user->id)
            ->where('current_step', CuentaCobroWorkflow::STEP_FACTURA)
            ->with(['tipo:id,name', 'project:id,name', 'tower:id,name', 'contractor:id,name'])
            ->orderByDesc('approved_at')
            ->get();

        // Anticipos ya radicados por el residente: la factura los legaliza (no crea otra cuenta por pagar)
        $anticipos = Anticipo::query()
            ->where('created_by', $user->id)
            ->with(['project:id,name', 'tower:id,name', 'contractor:id,name', 'contract:id,contract_code,contractor_name'])
            ->when($invoice?->contractor_id, fn ($q, $id) => $q->orderByRaw('CASE WHEN contractor_id = ? THEN 0 ELSE 1 END', [$id]))
            ->orderByDesc('id')
            ->get();

        // Contratos de los proyectos del residente para radicar el documento como anticipo nuevo: los del proveedor
        // del documento primero. Los que tienen otro proveedor asignado no se ofrecen.
        $contractorId = $invoice?->contractor_id;
        $contracts = !$user->can('anticipos.crear') ? collect() : ContratacionContract::query()
            ->accessibleBy($user)
            ->when($contractorId, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('contractor_id')->orWhere('contractor_id', $contractorId)))
            ->with(['project:id,name', 'tower:id,name'])
            ->when($contractorId, fn ($q) => $q->orderByRaw('CASE WHEN contractor_id = ? THEN 0 ELSE 1 END', [$contractorId]))
            ->orderBy('contract_code')
            ->get(['id', 'project_id', 'tower_id', 'contractor_id', 'contract_code', 'contractor_name', 'object']);

        return [
            'cortes' => $cortes->map(fn (Corte $corte) => [
                'id' => $corte->id,
                'code' => $corte->code,
                'label' => $corte->label(),
                'status' => $corte->status,
                'status_label' => CorteWorkflow::statusLabel($corte->status),
                'project' => $corte->project?->name,
                'tower' => $corte->tower?->name,
                'contractor_id' => $corte->contractor_id,
                'contractor' => $corte->contractor?->name,
                'contract_code' => $corte->contract?->contract_code,
                'invoices_count' => $corte->invoices_count,
                'approved_at' => $corte->approved_at?->toIso8601String(),
            ])->values(),
            'ordenes' => $ordenes->map(fn (Orden $orden) => [
                'id' => $orden->id,
                'code' => $orden->code,
                'description' => $orden->description,
                'project' => $orden->project?->name,
                'tower' => $orden->tower?->name,
                'approved_at' => $orden->approved_at?->toIso8601String(),
            ])->values(),
            'cuentas_cobro' => $cuentasCobro->map(fn (CuentaCobro $cuenta) => [
                'id' => $cuenta->id,
                'code' => $cuenta->code,
                'label' => $cuenta->reference(),
                'document_number' => $cuenta->document_number,
                'amount' => (float) $cuenta->amount,
                'contractor_id' => $cuenta->contractor_id,
                'contractor' => $cuenta->contractor?->name,
                'project' => $cuenta->project?->name,
                'tower' => $cuenta->tower?->name,
                'approved_at' => $cuenta->approved_at?->toIso8601String(),
            ])->values(),
            'anticipos' => $anticipos->map(fn (Anticipo $anticipo) => [
                'id' => $anticipo->id,
                'code' => $anticipo->code,
                'label' => $anticipo->reference(),
                'status' => $anticipo->status,
                'status_label' => AnticipoWorkflow::statusLabel($anticipo->status),
                'amount' => $anticipo->amount !== null ? (float) $anticipo->amount : null,
                'document_number' => $anticipo->document_number,
                'contractor_id' => $anticipo->contractor_id,
                'contractor' => $anticipo->contractor?->name ?? $anticipo->contract?->contractor_name,
                'project' => $anticipo->project?->name,
                'tower' => $anticipo->tower?->name,
            ])->values(),
            'contratos' => $contracts->map(fn (ContratacionContract $contract) => [
                'id' => $contract->id,
                'contract_code' => $contract->contract_code,
                'contractor_id' => $contract->contractor_id,
                'contractor_name' => $contract->contractor_name,
                'object' => $contract->object,
                'project' => $contract->project?->name,
                'tower' => $contract->tower?->name,
            ])->values(),
        ];
    }

    /**
     * El residente asocia la factura a su corte o a su orden con los soportes: queda procesada por obra y sigue
     * el flujo del corte (Facturado, aviso de Multifox) o de la orden (pasa a Entrada de almacén).
     * La factura queda en la carpeta del mes y se copia a la carpeta del corte (o de la orden), que es la que
     * queda registrada en el corte.
     *
     * La cotización se radica como anticipo del contrato elegido (target_id es el contrato): se copia a la carpeta
     * del anticipo y queda pendiente del Director de Obra.
     */
    public function associate(FacturacionInvoice $invoice, array $data, User $user): FacturacionInvoice
    {
        if ($invoice->status !== FacturacionInvoice::STATUS_PENDIENTE) {
            throw new InvalidArgumentException('Esta factura ya fue procesada por obra.');
        }

        // El valor no se pide al asociar: si Contabilidad no lo registró al cargar la factura, lo indica al aprobar
        // (el corte, la orden o el anticipo radicado desde la factura).
        $amount = $invoice->amount ?? ($data['amount'] ?? null);

        // Igual que en el corte, no se pide el proveedor al asociar: cuentas por pagar usa el de la factura del mes
        $contractorId = $invoice->contractor_id ?: ($data['contractor_id'] ?? null);

        $targetType = $data['target_type'];
        $target = match ($targetType) {
            FacturacionInvoice::TARGET_CORTE => Corte::find($data['target_id']),
            FacturacionInvoice::TARGET_ORDEN => Orden::find($data['target_id']),
            FacturacionInvoice::TARGET_ANTICIPO => ContratacionContract::query()->accessibleBy($user)->find($data['target_id']),
            FacturacionInvoice::TARGET_CUENTA_COBRO => CuentaCobro::find($data['target_id']),
            FacturacionInvoice::TARGET_LEGALIZACION => Anticipo::find($data['target_id']),
            default => null,
        };
        $this->assertCanAssociate($invoice, $target, $targetType, $amount, $contractorId, $user);

        // Los soportes se mueven a la carpeta del mes antes de la transacción (igual que los demás cargues)
        $supports = collect($data['support_tokens'] ?? [])
            ->map(fn (string $token) => $this->storage->claimSupportFile($token, $user, $invoice));

        // La copia del anticipo se hace dentro de la transacción (su carpeta lleva el código del anticipo)
        $copyPath = match ($targetType) {
            FacturacionInvoice::TARGET_CORTE => $this->corteStorage->copyInvoiceFile($target, $invoice->file_path),
            FacturacionInvoice::TARGET_ORDEN => $this->ordenStorage->copyStepFile($target, OrdenWorkflow::STEP_FACTURA, $invoice->file_path),
            FacturacionInvoice::TARGET_CUENTA_COBRO => $this->cuentaCobroStorage->copyStepFile($target, CuentaCobroWorkflow::STEP_FACTURA, $invoice->file_path),
            FacturacionInvoice::TARGET_LEGALIZACION => $this->anticipos->copyLegalizacionFile($target, $invoice->file_path),
            default => null,
        };
        $file = $copyPath ? [...$invoice->only(['file_size', 'file_mime']), 'file_name' => basename($copyPath), 'file_path' => $copyPath] : [];
        $comment = isset($data['comment']) ? (trim($data['comment']) ?: null) : null;

        try {
            [$invoice, $record] = $this->associateRecords($invoice, $target, $targetType, $amount, $contractorId, $file, $comment, $supports, $user, $copyPath);
        } catch (\Throwable $e) {
            // Sin asociación no debe quedar la copia en la carpeta del corte / orden / anticipo
            if ($copyPath) {
                $this->storage->delete($copyPath);
            }
            throw $e;
        }

        // Después del commit, igual que en el cargue normal de cada módulo
        match (true) {
            $targetType === FacturacionInvoice::TARGET_LEGALIZACION => null,
            $record instanceof CorteInvoice => $this->corteInvoices->notifyUploaded($record),
            $record instanceof Anticipo => $this->anticipos->notifySubmitted($record, $comment),
            $record instanceof CuentaCobroDocument => $this->cuentasCobro->notifyStepDocument($record),
            default => $this->ordenes->notifyStepDocument($record),
        };

        return $invoice;
    }

    /**
     * Registra la factura en el corte o en la orden (con la copia $file), o radica el anticipo con la cotización,
     * y la marca como procesada por obra.
     *
     * @return array{0: FacturacionInvoice, 1: CorteInvoice|OrdenDocument|Anticipo|CuentaCobroDocument}
     */
    protected function associateRecords(
        FacturacionInvoice $invoice, Corte|Orden|ContratacionContract|CuentaCobro|Anticipo $target, string $targetType, $amount, ?int $contractorId,
        array $file, ?string $comment, Collection $supports, User $user, ?string &$copyPath,
    ): array {
        return DB::transaction(function () use ($invoice, $target, $targetType, $amount, $contractorId, $file, $comment, $supports, $user, &$copyPath) {
            $invoice = FacturacionInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== FacturacionInvoice::STATUS_PENDIENTE) {
                throw new InvalidArgumentException('Otro usuario ya procesó esta factura.');
            }

            $record = match ($targetType) {
                FacturacionInvoice::TARGET_CORTE => $this->corteInvoices->register($target, [
                    'document_type' => FacturacionInvoice::DOCUMENT_TYPES[$invoice->document_type]['corte_type'],
                    'invoice_number' => $invoice->documentNumber(),
                    'related_document' => $invoice->related_document,
                    'amount' => $amount,
                    'observation' => $comment ?? $invoice->observation,
                ], $file, $user),
                FacturacionInvoice::TARGET_ORDEN => $this->ordenes->recordStepDocument($target, OrdenWorkflow::STEP_FACTURA, [
                    'number' => $invoice->documentNumber(),
                    'amount' => $amount,
                    'contractor_id' => $contractorId,
                    'observation' => $comment,
                ], $file, $user),
                FacturacionInvoice::TARGET_CUENTA_COBRO => $this->cuentasCobro->recordStepDocument($target, CuentaCobroWorkflow::STEP_FACTURA, [
                    'number' => $invoice->documentNumber(),
                    'amount' => $amount,
                    'observation' => $comment,
                ], $file, $user),
                FacturacionInvoice::TARGET_ANTICIPO => $this->anticipos->createFromFile([
                    'contract_id' => $target->id,
                    'contractor_id' => $contractorId,
                    'document_number' => $invoice->documentNumber(),
                    'amount' => $amount,
                    'description' => $invoice->observation,
                    'comment' => $comment,
                ], $invoice->only(['file_path', 'file_size', 'file_mime']), $user, $copyPath),
                FacturacionInvoice::TARGET_LEGALIZACION => $this->anticipos->recordLegalizacion($target, $invoice, $amount, $file, $comment, $user),
            };

            $invoice->update([
                'status' => FacturacionInvoice::STATUS_PROCESADA,
                'amount' => $amount,
                'contractor_id' => $contractorId,
                'target_type' => $targetType,
                'corte_id' => $targetType === FacturacionInvoice::TARGET_CORTE ? $target->id : null,
                'orden_id' => $targetType === FacturacionInvoice::TARGET_ORDEN ? $target->id : null,
                'corte_invoice_id' => $targetType === FacturacionInvoice::TARGET_CORTE ? $record->id : null,
                'orden_document_id' => $targetType === FacturacionInvoice::TARGET_ORDEN ? $record->id : null,
                'anticipo_id' => in_array($targetType, [FacturacionInvoice::TARGET_ANTICIPO, FacturacionInvoice::TARGET_LEGALIZACION], true) ? $record->id : null,
                'cuenta_cobro_id' => $targetType === FacturacionInvoice::TARGET_CUENTA_COBRO ? $target->id : null,
                'processed_comment' => $comment,
                'processed_by' => $user->id,
                'processed_at' => now(),
            ]);

            foreach ($supports as $support) {
                $invoice->supports()->create([...$support, 'uploaded_by' => $user->id]);
            }

            return [$invoice, $record];
        });
    }

    protected function assertCanAssociate(
        FacturacionInvoice $invoice, Corte|Orden|ContratacionContract|CuentaCobro|Anticipo|null $target, string $targetType, $amount, ?int $contractorId, User $user,
    ): void {
        // Cualquier documento del proveedor se asocia a corte, orden, cuenta de cobro o anticipo; solo el indirecto no
        if (FacturacionInvoice::isIndirecto($invoice->document_type)) {
            throw new InvalidArgumentException('Los indirectos no se asocian a obra: pasan a cuentas por pagar con la aprobación contable.');
        }

        if ($targetType === FacturacionInvoice::TARGET_LEGALIZACION) {
            if (!$target || $target->created_by !== $user->id) {
                throw new InvalidArgumentException('Solo quien radicó el anticipo puede asociarle la factura.');
            }
            return;
        }

        if ($targetType === FacturacionInvoice::TARGET_ANTICIPO) {
            if (!$user->can('anticipos.crear')) {
                throw new InvalidArgumentException('No tienes permiso para radicar anticipos.');
            }
            if (!$target) {
                throw new InvalidArgumentException('No tienes acceso al contrato seleccionado.');
            }
            if (!$contractorId) {
                throw new InvalidArgumentException('Indica el proveedor del documento.');
            }
            if ($target->contractor_id !== null && (int) $target->contractor_id !== (int) $contractorId) {
                throw new InvalidArgumentException('El contrato no pertenece al proveedor del documento.');
            }
            // El valor lo indica Contabilidad al aprobar el anticipo

            return;
        }

        if ($targetType === FacturacionInvoice::TARGET_CUENTA_COBRO) {
            if (!$target || $target->created_by !== $user->id) {
                throw new InvalidArgumentException('Solo quien radicó la cuenta de cobro puede asociarle la factura.');
            }
            if ($target->current_step !== CuentaCobroWorkflow::STEP_FACTURA) {
                throw new InvalidArgumentException("La cuenta de cobro {$target->code} no está esperando la factura.");
            }

            return;
        }

        $isCorte = $targetType === FacturacionInvoice::TARGET_CORTE;
        if (!$target || ($isCorte ? !$target->canAssociateInvoice($user) : $target->created_by !== $user->id)) {
            throw new InvalidArgumentException('Solo el residente responsable puede asociar facturas a su ' . ($isCorte ? 'corte.' : 'orden.'));
        }

        if ($isCorte && !in_array($target->status, CorteWorkflow::INVOICEABLE_STATUSES, true)) {
            throw new InvalidArgumentException("El {$target->label()} aún no tiene las tres aprobaciones.");
        }
        if ($isCorte && !self::corteAccepts($target, $invoice->document_type)) {
            throw new InvalidArgumentException(FacturacionInvoice::requiresRelatedDocument($invoice->document_type)
                ? "El {$target->label()} aún no tiene una factura que esta {$invoice->documentTypeLabel()} pueda afectar."
                : "El {$target->label()} ya tiene una factura vigente. Para corregirla carga primero la nota crédito que la anula (o usa una factura de reemplazo).");
        }

        if (!$isCorte) {
            if ($target->current_step !== OrdenWorkflow::STEP_FACTURA) {
                throw new InvalidArgumentException("La orden {$target->code} no está esperando la factura del proveedor.");
            }
        }
    }

    /**
     * Panel de Contabilidad: avance del mes, facturas pendientes por proveedor y, por residente, los cortes
     * aprobados y órdenes que siguen esperando factura (a quién le falta qué).
     */
    public function panel(User $user, ?string $period): array
    {
        $period = $this->parsePeriod($period ?: now()->format('Y-m'));
        $invoices = FacturacionInvoice::query()->whereDate('period', $period)->get();
        $pending = $invoices->where('status', FacturacionInvoice::STATUS_PENDIENTE);

        $cortes = Corte::query()
            ->accessibleBy($user)
            ->where('status', CorteWorkflow::STATUS_APROBADO)
            ->with(['creator:id,name,email', 'contractor:id,name', 'project:id,name', 'contract:id,contract_code'])
            ->orderBy('approved_at')
            ->get();

        $ordenes = Orden::query()
            ->accessibleBy($user)
            ->where('status', OrdenWorkflow::STATUS_PENDIENTE_FACTURA)
            ->with(['creator:id,name,email', 'project:id,name'])
            ->orderBy('approved_at')
            ->get();

        $processedBy = $invoices->where('status', FacturacionInvoice::STATUS_PROCESADA)->countBy('processed_by');

        $residentes = $cortes->pluck('creator')->merge($ordenes->pluck('creator'))->filter()->unique('id')
            ->map(function (User $residente) use ($cortes, $ordenes, $processedBy) {
                $own = fn (Collection $items) => $items->where('created_by', $residente->id)->values();

                return [
                    'id' => $residente->id,
                    'name' => $residente->name,
                    'email' => $residente->email,
                    'processed_in_period' => $processedBy->get($residente->id, 0),
                    'cortes' => $own($cortes)->map(fn (Corte $corte) => [
                        'id' => $corte->id,
                        'code' => $corte->code,
                        'label' => $corte->label(),
                        'contract_code' => $corte->contract?->contract_code,
                        'contractor' => $corte->contractor?->name,
                        'project' => $corte->project?->name,
                        'approved_at' => $corte->approved_at?->toIso8601String(),
                        'days_waiting' => $this->daysSince($corte->approved_at),
                    ]),
                    'ordenes' => $own($ordenes)->map(fn (Orden $orden) => [
                        'id' => $orden->id,
                        'code' => $orden->code,
                        'description' => $orden->description,
                        'project' => $orden->project?->name,
                        'approved_at' => $orden->approved_at?->toIso8601String(),
                        'days_waiting' => $this->daysSince($orden->approved_at),
                    ]),
                ];
            })
            ->sortByDesc(fn (array $r) => count($r['cortes']) + count($r['ordenes']))
            ->values();

        return [
            'period' => $period->format('Y-m'),
            'period_label' => FacturacionStorageService::monthLabel($period),
            'folder' => $this->storage->monthFolder($period),
            'summary' => [
                'total' => $invoices->count(),
                'processed' => $invoices->count() - $pending->count(),
                'pending' => $pending->count(),
                'total_amount' => (float) $invoices->sum('amount'),
                'pending_amount' => (float) $pending->sum('amount'),
                // Pendientes de meses anteriores que siguen sin procesar
                'pending_previous' => FacturacionInvoice::where('status', FacturacionInvoice::STATUS_PENDIENTE)->whereDate('period', '<', $period)->count(),
                'cortes_waiting' => $cortes->count(),
                'ordenes_waiting' => $ordenes->count(),
            ],
            'pending_by_supplier' => $pending->groupBy(fn (FacturacionInvoice $i) => $i->contractor_id ? "c{$i->contractor_id}" : mb_strtoupper($i->supplier_name))
                ->map(fn (Collection $items) => [
                    'supplier' => $items->first()->supplier_name,
                    'count' => $items->count(),
                    'amount' => (float) $items->sum('amount'),
                    'oldest_days' => $items->map(fn ($i) => $this->daysSince($i->created_at))->max(),
                    'documents' => $items->map(fn (FacturacionInvoice $i) => $i->documentNumber())->values(),
                ])
                ->sortByDesc('oldest_days')
                ->values(),
            'residentes' => $residentes,
        ];
    }

    public function downloadUrl(FacturacionInvoice $invoice): string
    {
        return $this->storage->downloadUrl($invoice->file_path, $invoice->file_name);
    }

    public function supportDownloadUrl(FacturacionInvoiceSupport $support): string
    {
        return $this->storage->downloadUrl($support->file_path, $support->file_name);
    }

    public function requestUpload(string $fileName, int $fileSize, ?string $mime, User $user): array
    {
        return $this->storage->requestUpload($fileName, $fileSize, $mime, $user);
    }

    /**
     * Proveedores de los cortes del residente que esperan factura: sus facturas pendientes se marcan como sugeridas.
     */
    protected function suggestedContractorIds(User $user): Collection
    {
        return Corte::query()
            ->where('created_by', $user->id)
            ->where('status', CorteWorkflow::STATUS_APROBADO)
            ->whereNotNull('contractor_id')
            ->distinct()
            ->pluck('contractor_id');
    }

    /**
     * "2026-10" -> primer día de ese mes.
     */
    protected function parsePeriod(string $value): Carbon
    {
        try {
            return Carbon::createFromFormat('Y-m-d', substr($value, 0, 7) . '-01')->startOfDay();
        } catch (\Throwable) {
            throw new InvalidArgumentException('El mes no es válido.');
        }
    }

    protected function daysSince($date): ?int
    {
        return $date ? (int) Carbon::parse($date)->startOfDay()->diffInDays(now()->startOfDay()) : null;
    }

    protected function present(FacturacionInvoice $invoice, User $user, Collection $suggested): array
    {
        $isPending = $invoice->status === FacturacionInvoice::STATUS_PENDIENTE;
        $target = match ($invoice->target_type) {
            FacturacionInvoice::TARGET_CORTE => ['type' => 'corte', 'id' => $invoice->corte_id, 'code' => $invoice->corte?->code, 'label' => $invoice->corte?->reference() ?? 'Corte eliminado'],
            FacturacionInvoice::TARGET_ORDEN => ['type' => 'orden', 'id' => $invoice->orden_id, 'code' => $invoice->orden?->code, 'label' => 'Orden ' . ($invoice->orden?->code ?? '—')],
            FacturacionInvoice::TARGET_PAGOS => ['type' => 'pagos', 'id' => $invoice->pago_cuenta_id, 'code' => null, 'label' => 'Cuentas por pagar · Indirectos'],
            FacturacionInvoice::TARGET_CUENTA_COBRO => ['type' => 'cuenta_cobro', 'id' => $invoice->cuenta_cobro_id, 'code' => $invoice->cuentaCobro?->code, 'label' => $invoice->cuentaCobro ? 'Cuenta de cobro ' . $invoice->cuentaCobro->reference() : 'Cuenta de cobro eliminada'],
            FacturacionInvoice::TARGET_ANTICIPO => ['type' => 'anticipo', 'id' => $invoice->anticipo_id, 'code' => $invoice->anticipo?->code, 'label' => $invoice->anticipo?->reference() ?? 'Anticipo eliminado'],
            FacturacionInvoice::TARGET_LEGALIZACION => ['type' => 'legalizacion_anticipo', 'id' => $invoice->anticipo_id, 'code' => $invoice->anticipo?->code, 'label' => $invoice->anticipo ? 'Legaliza anticipo ' . $invoice->anticipo->reference() : 'Anticipo eliminado'],
            default => null,
        };

        return [
            'id' => $invoice->id,
            'period' => $invoice->period->format('Y-m'),
            'period_label' => FacturacionStorageService::monthLabel($invoice->period),
            'document_type' => $invoice->document_type,
            'document_type_label' => $invoice->documentTypeLabel(),
            'document_number' => $invoice->documentNumber(),
            'invoice_number' => $invoice->invoice_number,
            'related_document' => $invoice->related_document,
            'supplier_name' => $invoice->supplier_name,
            'contractor' => $invoice->contractor,
            'amount' => $invoice->amount !== null ? (float) $invoice->amount : null,
            'observation' => $invoice->observation,
            'file_name' => $invoice->file_name,
            'file_size' => $invoice->file_size,
            'uploaded_by' => $invoice->uploader?->name,
            'created_at' => $invoice->created_at?->toIso8601String(),
            'days_pending' => $isPending ? $this->daysSince($invoice->created_at) : null,
            'status' => $invoice->status,
            'status_label' => FacturacionInvoice::STATUS_LABELS[$invoice->status] ?? $invoice->status,
            'target' => $target,
            'processed_by' => $invoice->processor?->name,
            'processed_at' => $invoice->processed_at?->toIso8601String(),
            'processed_comment' => $invoice->processed_comment,
            'supports' => $invoice->supports->map(fn (FacturacionInvoiceSupport $s) => [
                'id' => $s->id,
                'file_name' => $s->file_name,
                'file_size' => $s->file_size,
            ])->values(),
            'suggested' => $isPending && $invoice->contractor_id && $suggested->contains($invoice->contractor_id),
            // El indirecto se corrige (o se devuelve a obra) mientras espera la aprobación contable
            'can_edit' => ($isPending || $invoice->status === FacturacionInvoice::STATUS_PENDIENTE_CONTABLE) && $this->canManage($user),
            // Pendiente: Contabilidad; procesada (o indirecto en cuentas por pagar): facturacion.eliminar, con motivo
            'can_delete' => $isPending && $invoice->target_type !== FacturacionInvoice::TARGET_PAGOS
                ? $this->canManage($user)
                : $user->can('facturacion.eliminar'),
            'delete_requires_reason' => !$isPending || $invoice->target_type === FacturacionInvoice::TARGET_PAGOS,
            'can_associate' => $isPending && !FacturacionInvoice::isIndirecto($invoice->document_type) && $this->canAssociate($user),
            'can_approve_indirecto' => $invoice->status === FacturacionInvoice::STATUS_PENDIENTE_CONTABLE && $this->canApproveIndirecto($user),
        ];
    }
}
