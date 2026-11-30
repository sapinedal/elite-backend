<?php

namespace App\Http\Modules\Anticipos\Service;

use App\Http\Modules\Anticipos\Models\Anticipo;
use App\Http\Modules\Anticipos\Models\AnticipoHistory;
use App\Http\Modules\Contratacion\Models\ContratacionContract;
use App\Http\Modules\Facturacion\Models\FacturacionInvoice;
use App\Http\Modules\Ftra\Models\FtraContractor;
use App\Http\Modules\Pagos\Service\AccountingApprovalNotifier;
use App\Http\Modules\Pagos\Service\PagoService;
use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Anticipos de contratos:
 *
 *   Residente radica la cuenta de cobro -> Director de Obra -> Gerencia -> el residente adjunta el contrato u orden
 *   de compra al que se asocia -> Contabilidad genera el anticipo en Multifox y carga el soporte -> Aprobación de
 *   Contabilidad -> Cuadro de pagos (si lo devuelve, vuelve a Multifox)
 */
class AnticipoService
{
    public const SCOPE_MINE = 'mine';
    public const SCOPE_PENDING = 'pending';   // Anticipos que esperan una aprobación del usuario (o su soporte)
    public const SCOPE_ACCOUNTING = 'accounting'; // Aprobados que Contabilidad debe generar en Multifox
    public const SCOPE_ACCOUNTING_APPROVAL = 'accounting_approval'; // Cargados en Multifox por aprobar en Contabilidad
    public const SCOPE_ALL = 'all';

    public function __construct(
        protected AnticipoStorageService $storage,
        protected AnticipoNotificationService $notifications,
        protected PagoService $pagos,
        protected AccountingApprovalNotifier $accounting,
    ) {
    }

    protected function listRelations(): array
    {
        return [
            'project:id,name',
            'tower:id,name',
            'contract:id,contract_code,contractor_name',
            'contractor:id,name,nit',
            'creator:id,name',
        ];
    }

    /**
     * Catálogos del formulario: contratos accesibles (con su proyecto y frente), proveedores y lo que el usuario puede hacer.
     */
    public function catalogs(User $user): array
    {
        $contracts = ContratacionContract::query()
            ->accessibleBy($user)
            ->with(['project:id,name', 'tower:id,name'])
            ->orderBy('contract_code')
            ->get(['id', 'project_id', 'tower_id', 'contract_code', 'contractor_name', 'object']);

        return [
            'contracts' => $contracts->map(fn (ContratacionContract $c) => [
                'id' => $c->id,
                'contract_code' => $c->contract_code,
                'contractor_name' => $c->contractor_name,
                'object' => $c->object,
                'project_id' => $c->project_id,
                'project' => $c->project?->name,
                'tower' => $c->tower?->name,
            ])->values(),
            'projects' => $contracts->pluck('project')->filter()->unique('id')->sortBy('name')
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values(),
            'contractors' => FtraContractor::where('is_active', true)->orderBy('name')->get(['id', 'name', 'nit']),
            'max_upload_mb' => config('anticipos.max_upload_mb'),
            'review_stages' => AnticipoWorkflow::stagesFor($user),
            'can_view_all' => $user->can(AnticipoWorkflow::PERMISSION_VIEW_ALL),
            'can_create' => $user->can('anticipos.crear'),
            'can_contabilizar' => AnticipoWorkflow::canContabilizar($user),
            'can_approve_accounting' => AnticipoWorkflow::canApproveAccounting($user),
            ...AnticipoWorkflow::toArray(),
        ];
    }

    public function listAnticipos(User $user, string $scope, array $filters = [])
    {
        $query = $this->scopedQuery($user, $scope)->with($this->listRelations());

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['project_id'])) {
            $query->where('project_id', $filters['project_id']);
        }
        if (!empty($filters['search'])) {
            $search = '%' . $filters['search'] . '%';
            $query->where(function ($q) use ($search) {
                $q->where('code', 'ilike', $search)
                  ->orWhere('document_number', 'ilike', $search)
                  ->orWhere('multifox_number', 'ilike', $search)
                  ->orWhereHas('contract', fn ($sub) => $sub->where('contract_code', 'ilike', $search)->orWhere('contractor_name', 'ilike', $search))
                  ->orWhereHas('contractor', fn ($sub) => $sub->where('name', 'ilike', $search)->orWhere('nit', 'ilike', $search));
            });
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (Anticipo $anticipo) => $this->present($anticipo, $user));
    }

    public function counts(User $user): array
    {
        return [
            self::SCOPE_MINE => $this->scopedQuery($user, self::SCOPE_MINE)->count(),
            self::SCOPE_PENDING => $this->scopedQuery($user, self::SCOPE_PENDING)->count(),
            self::SCOPE_ACCOUNTING => AnticipoWorkflow::canContabilizar($user) ? $this->scopedQuery($user, self::SCOPE_ACCOUNTING)->count() : 0,
            self::SCOPE_ACCOUNTING_APPROVAL => AnticipoWorkflow::canApproveAccounting($user) ? $this->scopedQuery($user, self::SCOPE_ACCOUNTING_APPROVAL)->count() : 0,
        ];
    }

    protected function scopedQuery(User $user, string $scope): Builder
    {
        $query = Anticipo::query();

        if ($scope === self::SCOPE_PENDING) {
            // Aprobaciones del usuario y sus anticipos aprobados esperando el contrato / orden de compra
            return $query->accessibleBy($user)->where(fn ($q) => $q
                ->whereIn('current_stage', AnticipoWorkflow::stagesFor($user) ?: ['__none__'])
                ->orWhere(fn ($sub) => $sub->where('status', AnticipoWorkflow::STATUS_PENDIENTE_SOPORTE)->where('created_by', $user->id)));
        }

        if ($scope === self::SCOPE_ACCOUNTING && AnticipoWorkflow::canContabilizar($user)) {
            return $query->accessibleBy($user)->where('status', AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD);
        }

        if ($scope === self::SCOPE_ACCOUNTING_APPROVAL && AnticipoWorkflow::canApproveAccounting($user)) {
            return $query->accessibleBy($user)->where('status', AnticipoWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE);
        }

        if ($scope === self::SCOPE_ALL && ($user->can(AnticipoWorkflow::PERMISSION_VIEW_ALL) || AnticipoWorkflow::canContabilizar($user) || AnticipoWorkflow::canApproveAccounting($user))) {
            return $query->accessibleBy($user);
        }

        return $query->where('created_by', $user->id);
    }

    public function getAnticipo(Anticipo $anticipo, User $user): array
    {
        $anticipo->load([...$this->listRelations(), 'history.user:id,name', 'multifoxUser:id,name', 'supportUser:id,name']);

        return $this->present($anticipo, $user, true);
    }

    /**
     * El residente que lo radicó, los aprobadores, Contabilidad y quienes tienen anticipos.ver_todos
     * (con acceso al proyecto) pueden consultarlo.
     */
    public function canView(Anticipo $anticipo, User $user): bool
    {
        if ($anticipo->created_by === $user->id) {
            return true;
        }
        if (!$user->canAccessProject($anticipo->project_id)) {
            return false;
        }

        return $user->can(AnticipoWorkflow::PERMISSION_VIEW_ALL)
            || AnticipoWorkflow::stagesFor($user) !== []
            || AnticipoWorkflow::canContabilizar($user)
            || AnticipoWorkflow::canApproveAccounting($user);
    }

    public function canReview(Anticipo $anticipo, User $user): bool
    {
        return $anticipo->current_stage !== null
            && in_array($anticipo->current_stage, AnticipoWorkflow::stagesFor($user), true)
            && $user->canAccessProject($anticipo->project_id);
    }

    public function canResubmit(Anticipo $anticipo, User $user): bool
    {
        return $anticipo->status === AnticipoWorkflow::STATUS_DEVUELTO && $anticipo->created_by === $user->id;
    }

    /**
     * Después de Gerencia, el residente que lo radicó adjunta el contrato u orden de compra.
     */
    public function canUploadSupport(Anticipo $anticipo, User $user): bool
    {
        // También los aprobados antes de existir este paso que siguen sin contrato / OC (ya en Multifox o en pagos)
        return $anticipo->created_by === $user->id
            && $anticipo->support_file_path === null
            && in_array($anticipo->status, AnticipoWorkflow::SUPPORT_STATUSES, true);
    }

    public function canRegisterMultifox(Anticipo $anticipo, User $user): bool
    {
        return $anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD
            && AnticipoWorkflow::canContabilizar($user)
            && $user->canAccessProject($anticipo->project_id);
    }

    public function canReviewAccounting(Anticipo $anticipo, User $user): bool
    {
        return $anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE
            && AnticipoWorkflow::canApproveAccounting($user)
            && $user->canAccessProject($anticipo->project_id);
    }

    public function requestUpload(string $fileName, int $fileSize, ?string $mime, User $user): array
    {
        return $this->storage->requestUpload($fileName, $fileSize, $mime, $user);
    }

    /**
     * Radica el anticipo con la cuenta de cobro ya subida a S3 y lo deja pendiente del Director de Obra.
     * El proyecto y el frente salen del contrato.
     */
    public function createAnticipo(array $data, User $user): Anticipo
    {
        $anticipo = DB::transaction(fn () => $this->register(
            $data,
            fn (string $folder) => $this->storage->claimFile($data['upload_token'], $user, $folder),
            $user,
        ));

        // Los correos se envían después del commit para no avisar de un anticipo que no quedó guardado
        $this->notifySubmitted($anticipo, $data['comment'] ?? null);

        return $anticipo;
    }

    /**
     * Radica el anticipo con un archivo que ya está en S3 ($source: file_path, file_size, file_mime; la cotización de
     * las facturas del mes), copiándolo a la
     * carpeta del anticipo. Se llama dentro de la transacción de quien lo usa, que avisa con notifySubmitted()
     * después del commit. $copied recibe la ruta de la copia para borrarla si la transacción falla.
     */
    public function createFromFile(array $data, array $source, User $user, ?string &$copied = null): Anticipo
    {
        return $this->register($data, function (string $folder) use ($source, &$copied) {
            $copied = $this->storage->copyTo($source['file_path'], $folder);

            return [
                'file_name' => basename($copied),
                'file_path' => $copied,
                'file_size' => $source['file_size'] ?? 0,
                'file_mime' => $source['file_mime'] ?? null,
            ];
        }, $user);
    }

    /**
     * Copia la factura que legaliza el anticipo (desde Facturas del mes) a la subcarpeta Legalizacion del anticipo.
     */
    public function copyLegalizacionFile(Anticipo $anticipo, string $path): ?string
    {
        return $anticipo->storage_path ? $this->storage->copyTo($path, $anticipo->storage_path . '/Legalizacion') : null;
    }

    /**
     * Factura que legaliza un anticipo ya radicado: queda en su historial (con la copia) y no crea otra cuenta por
     * pagar ni cambia el estado del anticipo. Corre dentro de la transacción de Facturas del mes.
     */
    public function recordLegalizacion(Anticipo $anticipo, FacturacionInvoice $invoice, $amount, array $file, ?string $comment, User $user): Anticipo
    {
        $detail = $invoice->documentTypeLabel() . " {$invoice->documentNumber()}"
            . ($amount !== null ? ' por $' . number_format((float) $amount, 0, ',', '.') : '');
        $anticipo->history()->create([
            'stage' => null,
            'action' => AnticipoHistory::ACTION_LEGALIZADO,
            'comment' => "Legalizado con {$detail}." . ($comment ? " {$comment}" : ''),
            'file_name' => $file['file_name'] ?? $invoice->file_name,
            'file_path' => $file['file_path'] ?? $invoice->file_path,
            'user_id' => $user->id,
        ]);

        return $anticipo;
    }

    public function notifySubmitted(Anticipo $anticipo, ?string $comment = null): void
    {
        $this->notifications->submitted($anticipo, false, $comment);
    }

    /**
     * Crea el anticipo pendiente del Director de Obra. $file recibe la carpeta del anticipo y devuelve los datos
     * del archivo ya guardado en ella. Debe correr dentro de una transacción.
     */
    protected function register(array $data, callable $file, User $user): Anticipo
    {
        $contract = $this->accessibleContract($data['contract_id'], $user);
        $firstStage = AnticipoWorkflow::firstStage();

        // El código se reserva antes de mover el archivo: la carpeta del anticipo lleva su código
        $anticipo = Anticipo::create([
            ...$this->fields($data, $contract),
            'status' => AnticipoWorkflow::STAGES[$firstStage]['status'],
            'current_stage' => $firstStage,
            'created_by' => $user->id,
            'file_name' => '',
            'file_path' => '',
        ]);
        $anticipo->update(['code' => 'ANT-' . str_pad((string) $anticipo->id, 4, '0', STR_PAD_LEFT)]);

        $folder = $this->storage->folderFor($contract, $anticipo->code);
        $anticipo->update(['storage_path' => $folder, ...$file($folder)]);

        $this->log($anticipo, AnticipoHistory::ACTION_RADICADO, $user, null, $data['comment'] ?? null, $anticipo);

        return $anticipo;
    }

    /**
     * Aprueba o devuelve el anticipo en la etapa actual. Con la última aprobación pasa a Contabilidad.
     */
    public function review(Anticipo $anticipo, string $decision, ?string $comment, User $user): Anticipo
    {
        [$anticipo, $stage] = DB::transaction(function () use ($anticipo, $decision, $comment, $user) {
            // Bloqueo de fila: si dos aprobadores actúan a la vez, el segundo ve el estado ya actualizado
            $anticipo = Anticipo::whereKey($anticipo->id)->lockForUpdate()->firstOrFail();

            if (!$this->canReview($anticipo, $user)) {
                throw new InvalidArgumentException('Este anticipo ya no está pendiente de tu aprobación.');
            }

            $stage = $anticipo->current_stage;

            if ($decision === 'aprobar') {
                $nextStage = AnticipoWorkflow::nextStage($stage);
                $anticipo->update($nextStage
                    ? ['status' => AnticipoWorkflow::STAGES[$nextStage]['status'], 'current_stage' => $nextStage]
                    : ['status' => AnticipoWorkflow::STATUS_PENDIENTE_SOPORTE, 'current_stage' => null, 'approved_at' => now()]);
                $this->log($anticipo, AnticipoHistory::ACTION_APROBADO, $user, $stage, $comment);
            } else {
                $anticipo->update([
                    'status' => AnticipoWorkflow::STATUS_DEVUELTO,
                    'current_stage' => null,
                    'returned_stage' => $stage,
                ]);
                $this->log($anticipo, AnticipoHistory::ACTION_DEVUELTO, $user, $stage, $comment);
            }

            return [$anticipo, $stage];
        });

        $decision === 'aprobar'
            ? $this->notifications->approved($anticipo, $stage, $comment)
            : $this->notifications->returned($anticipo, $stage, (string) $comment);

        return $anticipo;
    }

    /**
     * El residente corrige un anticipo devuelto (datos y/o cuenta de cobro) y lo reenvía: vuelve al Director de Obra.
     * Si cambia el contrato, la carpeta pasa a ser la del nuevo contrato y la cuenta de cobro vigente se lleva allá.
     */
    public function resubmit(Anticipo $anticipo, array $data, User $user): Anticipo
    {
        if (!$this->canResubmit($anticipo, $user)) {
            throw new InvalidArgumentException('Solo el residente que radicó el anticipo puede reenviarlo cuando está devuelto.');
        }

        $contract = $this->accessibleContract($data['contract_id'], $user);
        $folder = $contract->id === $anticipo->contract_id && $anticipo->storage_path
            ? $anticipo->storage_path
            : $this->storage->folderFor($contract, $anticipo->code);

        $file = [];
        if (!empty($data['upload_token'])) {
            $file = $this->storage->claimFile($data['upload_token'], $user, $folder);
        } elseif ($folder !== $anticipo->storage_path) {
            $path = $this->storage->moveTo($anticipo->file_path, $folder);
            $file = ['file_path' => $path, 'file_name' => basename($path)];
        }

        $firstStage = AnticipoWorkflow::firstStage();

        $anticipo = DB::transaction(function () use ($anticipo, $data, $contract, $folder, $file, $user, $firstStage) {
            $anticipo->update([
                ...$this->fields($data, $contract),
                'storage_path' => $folder,
                'status' => AnticipoWorkflow::STAGES[$firstStage]['status'],
                'current_stage' => $firstStage,
                ...$file,
            ]);

            $this->log($anticipo, AnticipoHistory::ACTION_REENVIADO, $user, null, $data['comment'] ?? null, $file ? $anticipo : null);

            return $anticipo;
        });

        $this->notifications->submitted($anticipo, true, $data['comment'] ?? null);

        return $anticipo;
    }

    /**
     * El residente adjunta el contrato u orden de compra al que se asocia el anticipo: pasa a Contabilidad (Multifox).
     */
    public function uploadSupport(Anticipo $anticipo, array $data, User $user): Anticipo
    {
        if (!$this->canUploadSupport($anticipo, $user)) {
            throw new InvalidArgumentException('Solo el residente que radicó el anticipo puede adjuntar el contrato u orden de compra cuando está aprobado.');
        }

        $file = $this->storage->claimFile($data['upload_token'], $user, $anticipo->storage_path);
        $comment = isset($data['comment']) ? (trim($data['comment']) ?: null) : null;

        $anticipo = DB::transaction(function () use ($anticipo, $file, $comment, $user) {
            $anticipo = Anticipo::whereKey($anticipo->id)->lockForUpdate()->firstOrFail();
            if ($anticipo->support_file_path !== null || !in_array($anticipo->status, AnticipoWorkflow::SUPPORT_STATUSES, true)) {
                throw new InvalidArgumentException('Este anticipo ya tiene su contrato u orden de compra.');
            }

            // Solo el que espera el soporte avanza a Contabilidad; los anteriores a este paso conservan su estado
            $advances = $anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_SOPORTE;
            $anticipo->update([
                ...($advances ? ['status' => AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD] : []),
                'support_file_name' => $file['file_name'],
                'support_file_path' => $file['file_path'],
                'support_file_size' => $file['file_size'],
                'support_file_mime' => $file['file_mime'],
                'support_by' => $user->id,
                'support_at' => now(),
            ]);

            $anticipo->history()->create([
                'stage' => AnticipoWorkflow::STEP_SOPORTE,
                'action' => AnticipoHistory::ACTION_SOPORTE,
                'comment' => 'Contrato / orden de compra adjunto.' . ($advances ? ' Pendiente de Contabilidad (Multifox).' : '') . ($comment ? " {$comment}" : ''),
                'file_name' => $file['file_name'],
                'file_path' => $file['file_path'],
                'user_id' => $user->id,
            ]);

            return $anticipo;
        });

        if ($anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD && $anticipo->wasChanged('status')) {
            $this->notifications->supportUploaded($anticipo, $comment);
        }

        return $anticipo;
    }

    /**
     * Contabilidad carga el anticipo generado en Multifox (número y soporte): pasa a la aprobación de Contabilidad.
     */
    public function registerMultifox(Anticipo $anticipo, array $data, User $user): Anticipo
    {
        if (!$this->canRegisterMultifox($anticipo, $user)) {
            throw new InvalidArgumentException('Este anticipo no está pendiente de Contabilidad o no puedes gestionarlo.');
        }

        $file = $this->storage->claimFile($data['upload_token'], $user, $anticipo->storage_path);
        $comment = isset($data['comment']) ? (trim($data['comment']) ?: null) : null;

        $anticipo = DB::transaction(function () use ($anticipo, $data, $file, $comment, $user) {
            $anticipo = Anticipo::whereKey($anticipo->id)->lockForUpdate()->firstOrFail();
            if ($anticipo->status !== AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD) {
                throw new InvalidArgumentException('Otro usuario ya cargó el anticipo de Multifox.');
            }

            $anticipo->update([
                'status' => AnticipoWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE,
                'multifox_number' => trim($data['multifox_number']),
                'multifox_file_name' => $file['file_name'],
                'multifox_file_path' => $file['file_path'],
                'multifox_file_size' => $file['file_size'],
                'multifox_file_mime' => $file['file_mime'],
                'multifox_by' => $user->id,
                'multifox_at' => now(),
            ]);

            $anticipo->history()->create([
                'stage' => AnticipoWorkflow::STEP_CONTABILIDAD,
                'action' => AnticipoHistory::ACTION_MULTIFOX,
                'comment' => "Anticipo N.º {$anticipo->multifox_number} generado en Multifox. Pendiente de aprobación de Contabilidad." . ($comment ? " {$comment}" : ''),
                'file_name' => $file['file_name'],
                'file_path' => $file['file_path'],
                'user_id' => $user->id,
            ]);

            return $anticipo;
        });

        $this->accounting->pending('anticipos', $anticipo->project_id, $this->accountingPayload($anticipo), $comment);

        return $anticipo;
    }

    /**
     * Contabilidad aprueba el anticipo cargado en Multifox (pasa al cuadro de pagos) o lo devuelve a quien lo genera
     * en Multifox, que debe cargarlo de nuevo. Al aprobar, Contabilidad confirma (o corrige) el valor con el que pasa
     * al cuadro de pagos; si no lo envía, se usa el valor radicado.
     */
    public function reviewAccounting(Anticipo $anticipo, string $decision, ?string $comment, User $user, ?float $amount = null): Anticipo
    {
        $comment = $comment !== null ? (trim($comment) ?: null) : null;
        if (!$this->canReviewAccounting($anticipo, $user)) {
            throw new InvalidArgumentException('Este anticipo no está pendiente de la aprobación de Contabilidad o no puedes aprobarlo.');
        }
        if ($decision === 'devolver' && !$comment) {
            throw new InvalidArgumentException('Indica el motivo de la devolución para que sepan qué corregir.');
        }

        $multifoxEmail = $anticipo->multifoxUser?->email;

        $anticipo = DB::transaction(function () use ($anticipo, $decision, $comment, $user, $amount) {
            $anticipo = Anticipo::whereKey($anticipo->id)->lockForUpdate()->firstOrFail();
            if ($anticipo->status !== AnticipoWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE) {
                throw new InvalidArgumentException('Otro usuario ya revisó este anticipo.');
            }

            if ($decision === 'aprobar') {
                $previous = (float) $anticipo->amount;
                $amount = round($amount ?: $previous, 2);
                if ($amount <= 0) {
                    throw new InvalidArgumentException('Indica el valor del anticipo: con él pasa al cuadro de pagos.');
                }
                if ($amount !== $previous) {
                    $anticipo->update(['amount' => $amount]);
                    $this->log($anticipo, AnticipoHistory::ACTION_CONTABILIDAD_APROBADA, $user, AnticipoWorkflow::STEP_APROBACION_CONTABLE,
                        $previous > 0
                            ? 'Contabilidad ajustó el valor de $' . number_format($previous, 0, ',', '.') . ' a $' . number_format($amount, 0, ',', '.') . '.'
                            : 'Contabilidad registró el valor de $' . number_format($amount, 0, ',', '.') . '.');
                    // Si se radicó desde una factura del mes sin valor, la factura queda con el valor aprobado (como en los cortes)
                    FacturacionInvoice::where('anticipo_id', $anticipo->id)
                        ->where('target_type', FacturacionInvoice::TARGET_ANTICIPO)
                        ->whereNull('amount')
                        ->update(['amount' => $amount]);
                }
                $anticipo->update(['status' => AnticipoWorkflow::STATUS_COMPLETADO]);
                $this->log($anticipo, AnticipoHistory::ACTION_CONTABILIDAD_APROBADA, $user, AnticipoWorkflow::STEP_APROBACION_CONTABLE,
                    'Aprobado por Contabilidad. Pasa al cuadro de pagos.' . ($comment ? " {$comment}" : ''));
                $this->pagos->registerFromAnticipo($anticipo, $user);
            } else {
                // Vuelve a Multifox: el soporte anterior queda en el historial
                $anticipo->update([
                    'status' => AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD,
                    'multifox_number' => null,
                    'multifox_file_name' => null,
                    'multifox_file_path' => null,
                    'multifox_file_size' => null,
                    'multifox_file_mime' => null,
                    'multifox_by' => null,
                    'multifox_at' => null,
                ]);
                $this->log($anticipo, AnticipoHistory::ACTION_CONTABILIDAD_DEVUELTA, $user, AnticipoWorkflow::STEP_APROBACION_CONTABLE,
                    "Devuelto por Contabilidad a Multifox. {$comment}");
            }

            return $anticipo;
        });

        if ($decision === 'aprobar') {
            // El flujo: residente y aprobadores saben que pasó al cuadro de pagos
            $this->notifications->completed($anticipo, $comment);
        } else {
            $multifox = $this->accounting->usersWith([AnticipoWorkflow::PERMISSION_CONTABILIZAR, 'correos.anticipos.contabilidad'], $anticipo->project_id)->push($multifoxEmail);
            $this->accounting->returned('anticipos', $anticipo->project_id, $multifox, [...$this->accountingPayload($anticipo), 'returned_to' => 'Multifox'], (string) $comment, $user->name);
        }

        return $anticipo;
    }

    protected function accountingPayload(Anticipo $anticipo): array
    {
        $anticipo->loadMissing(['project:id,name', 'tower:id,name', 'contractor:id,name,nit', 'contract:id,contract_code,contractor_name', 'creator:id,name']);

        return [
            'module' => 'Anticipos',
            'reference' => "Anticipo {$anticipo->reference()}",
            'details' => [
                'Anticipo' => $anticipo->code,
                'N.º Multifox' => $anticipo->multifox_number,
                'Contrato / OC adjunto' => $anticipo->support_file_name,
                'Valor' => $anticipo->amountLabel(),
                'Contrato' => $anticipo->contract?->contract_code,
                'Proveedor' => $anticipo->contractor?->name ?? $anticipo->contract?->contractor_name,
                'Proyecto / Torre' => trim(($anticipo->project?->name ?? '—') . ($anticipo->tower ? ' · ' . $anticipo->tower->name : '')),
                'Radicado por' => $anticipo->creator?->name,
            ],
            'cta_url' => config('anticipos.frontend_url') . '/app/contratacion/anticipos?anticipo=' . $anticipo->id,
            // Pestaña que abre el botón del correo según a quién le llega
            'tabs' => ['pending' => 'accounting_approval', 'returned' => 'accounting'],
        ];
    }

    /**
     * Factura de Facturas del mes que legaliza este anticipo.
     */
    public function legalizacionUrl(Anticipo $anticipo, int $invoiceId): array
    {
        $invoice = FacturacionInvoice::where('anticipo_id', $anticipo->id)
            ->where('target_type', FacturacionInvoice::TARGET_LEGALIZACION)
            ->find($invoiceId);
        if (!$invoice) {
            throw new InvalidArgumentException('La factura de legalización no existe.');
        }

        return [$this->storage->downloadUrl($invoice->file_path, $invoice->file_name), $invoice->file_name];
    }

    public function downloadUrl(Anticipo $anticipo, bool $multifox = false, bool $support = false): string
    {
        if ($support) {
            if (!$anticipo->support_file_path) {
                throw new InvalidArgumentException('Este anticipo aún no tiene el contrato u orden de compra.');
            }

            return $this->storage->downloadUrl($anticipo->support_file_path, $anticipo->support_file_name);
        }
        if ($multifox && !$anticipo->multifox_file_path) {
            throw new InvalidArgumentException('Este anticipo aún no tiene el soporte de Multifox.');
        }

        return $multifox
            ? $this->storage->downloadUrl($anticipo->multifox_file_path, $anticipo->multifox_file_name)
            : $this->storage->downloadUrl($anticipo->file_path, $anticipo->file_name);
    }

    /**
     * Estado de cada aprobación (ciclo actual) y del paso de Contabilidad, para la línea de tiempo.
     */
    public function progress(Anticipo $anticipo): array
    {
        $history = $anticipo->exists ? $anticipo->history()->with('user:id,name')->get() : collect();
        $cycleStart = $history->whereIn('action', [AnticipoHistory::ACTION_RADICADO, AnticipoHistory::ACTION_REENVIADO])->max('id') ?? 0;
        $cycle = $history->where('id', '>', $cycleStart);

        $stages = array_map(function (string $stage) use ($anticipo, $cycle) {
            $entry = $cycle->where('stage', $stage)->whereIn('action', [AnticipoHistory::ACTION_APROBADO, AnticipoHistory::ACTION_DEVUELTO])->last();

            return [
                'key' => $stage,
                'label' => AnticipoWorkflow::STAGES[$stage]['label'],
                'kind' => 'approval',
                'state' => match (true) {
                    $entry?->action === AnticipoHistory::ACTION_APROBADO => 'aprobado',
                    $entry?->action === AnticipoHistory::ACTION_DEVUELTO => 'devuelto',
                    $anticipo->current_stage === $stage => 'actual',
                    default => 'pendiente',
                },
                'user' => $entry?->user?->name,
                'at' => $entry?->created_at?->toIso8601String(),
            ];
        }, array_keys(AnticipoWorkflow::STAGES));

        // Contrato / orden de compra que adjunta el residente después de Gerencia
        $support = $history->where('action', AnticipoHistory::ACTION_SOPORTE)->last();
        // Solo está hecho si tiene el contrato / OC adjunto (los aprobados antes de este paso lo pueden adjuntar después)
        $supported = $anticipo->support_file_path !== null;
        $stages[] = [
            'key' => AnticipoWorkflow::STEP_SOPORTE,
            'label' => 'Contrato / OC',
            'kind' => 'document',
            'state' => match (true) {
                $anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_SOPORTE => 'actual',
                $supported => 'aprobado',
                default => 'pendiente',
            },
            'user' => $supported ? $support?->user?->name : null,
            'at' => $supported ? $support?->created_at?->toIso8601String() : null,
        ];

        $multifox = $history->where('action', AnticipoHistory::ACTION_MULTIFOX)->last();
        $loaded = in_array($anticipo->status, [AnticipoWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE, AnticipoWorkflow::STATUS_COMPLETADO], true);
        $stages[] = [
            'key' => AnticipoWorkflow::STEP_CONTABILIDAD,
            'label' => 'Anticipo Multifox',
            'kind' => 'document',
            'state' => match (true) {
                $loaded => 'aprobado',
                $anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD => 'actual',
                default => 'pendiente',
            },
            'user' => $loaded ? $multifox?->user?->name : null,
            'at' => $loaded ? $multifox?->created_at?->toIso8601String() : null,
        ];

        $accounting = $history->whereIn('action', [AnticipoHistory::ACTION_CONTABILIDAD_APROBADA, AnticipoHistory::ACTION_CONTABILIDAD_DEVUELTA])->last();
        $stages[] = [
            'key' => AnticipoWorkflow::STEP_APROBACION_CONTABLE,
            'label' => 'Aprobación Contabilidad',
            'kind' => 'approval',
            'state' => match (true) {
                $anticipo->status === AnticipoWorkflow::STATUS_COMPLETADO => 'aprobado',
                $anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_APROBACION_CONTABLE => 'actual',
                $anticipo->status === AnticipoWorkflow::STATUS_PENDIENTE_CONTABILIDAD && $accounting?->action === AnticipoHistory::ACTION_CONTABILIDAD_DEVUELTA => 'devuelto',
                default => 'pendiente',
            },
            'user' => $accounting?->user?->name,
            'at' => $accounting?->created_at?->toIso8601String(),
        ];

        return $stages;
    }

    protected function accessibleContract(int $contractId, User $user): ContratacionContract
    {
        $contract = ContratacionContract::query()->accessibleBy($user)->find($contractId);
        if (!$contract) {
            throw new InvalidArgumentException('No tienes acceso al contrato seleccionado.');
        }

        return $contract;
    }

    protected function fields(array $data, ContratacionContract $contract): array
    {
        return [
            'contract_id' => $contract->id,
            'project_id' => $contract->project_id,
            'tower_id' => $contract->tower_id,
            'contractor_id' => $data['contractor_id'],
            'document_number' => trim($data['document_number']),
            'amount' => $data['amount'] ?? null,
            'description' => isset($data['description']) ? (trim($data['description']) ?: null) : null,
        ];
    }

    protected function log(Anticipo $anticipo, string $action, User $user, ?string $stage, ?string $comment, ?Anticipo $withFile = null): void
    {
        $anticipo->history()->create([
            'stage' => $stage,
            'action' => $action,
            'comment' => $comment ? trim($comment) : null,
            'file_name' => $withFile?->file_name,
            'file_path' => $withFile?->file_path,
            'user_id' => $user->id,
        ]);
    }

    protected function present(Anticipo $anticipo, User $user, bool $withDetail = false): array
    {
        $data = [
            'id' => $anticipo->id,
            'code' => $anticipo->code,
            'contract_id' => $anticipo->contract_id,
            'contract' => $anticipo->contract ? [
                'id' => $anticipo->contract->id,
                'contract_code' => $anticipo->contract->contract_code,
                'contractor_name' => $anticipo->contract->contractor_name,
            ] : null,
            'project_id' => $anticipo->project_id,
            'project' => $anticipo->project,
            'tower' => $anticipo->tower,
            'contractor_id' => $anticipo->contractor_id,
            'contractor' => $anticipo->contractor,
            'document_number' => $anticipo->document_number,
            'amount' => $anticipo->amount !== null ? (float) $anticipo->amount : null,
            'description' => $anticipo->description,
            'status' => $anticipo->status,
            'status_label' => AnticipoWorkflow::statusLabel($anticipo->status),
            'current_stage' => $anticipo->current_stage,
            'current_stage_label' => AnticipoWorkflow::stageLabel($anticipo->current_stage),
            'returned_stage_label' => AnticipoWorkflow::stageLabel($anticipo->returned_stage),
            'file_name' => $anticipo->file_name,
            'file_size' => $anticipo->file_size,
            'multifox_number' => $anticipo->multifox_number,
            'created_by' => $anticipo->creator ? ['id' => $anticipo->creator->id, 'name' => $anticipo->creator->name] : null,
            'created_at' => $anticipo->created_at?->toIso8601String(),
            'approved_at' => $anticipo->approved_at?->toIso8601String(),
            'multifox_at' => $anticipo->multifox_at?->toIso8601String(),
            'can_review' => $this->canReview($anticipo, $user),
            'can_resubmit' => $this->canResubmit($anticipo, $user),
            'can_upload_support' => $this->canUploadSupport($anticipo, $user),
            'can_register_multifox' => $this->canRegisterMultifox($anticipo, $user),
            'can_review_accounting' => $this->canReviewAccounting($anticipo, $user),
            'can_delete' => $user->can('anticipos.eliminar'),
        ];

        if ($withDetail) {
            $data['storage_path'] = $anticipo->storage_path;
            $data['support_file_name'] = $anticipo->support_file_name;
            $data['support_file_size'] = $anticipo->support_file_size;
            $data['support_by'] = $anticipo->supportUser?->name;
            $data['support_at'] = $anticipo->support_at?->toIso8601String();
            $data['multifox_file_name'] = $anticipo->multifox_file_name;
            $data['multifox_file_size'] = $anticipo->multifox_file_size;
            $data['multifox_by'] = $anticipo->multifoxUser?->name;
            $data['progress'] = $this->progress($anticipo);
            // Facturas que legalizan el anticipo (asociadas desde Facturas del mes)
            $data['legalizaciones'] = FacturacionInvoice::where('anticipo_id', $anticipo->id)
                ->where('target_type', FacturacionInvoice::TARGET_LEGALIZACION)
                ->with('processor:id,name')
                ->orderBy('id')
                ->get()
                ->map(fn (FacturacionInvoice $invoice) => [
                    'id' => $invoice->id,
                    'document_type_label' => $invoice->documentTypeLabel(),
                    'document_number' => $invoice->documentNumber(),
                    'amount' => $invoice->amount !== null ? (float) $invoice->amount : null,
                    'file_name' => $invoice->file_name,
                    'file_size' => $invoice->file_size,
                    'processed_by' => $invoice->processor?->name,
                    'processed_at' => $invoice->processed_at?->toIso8601String(),
                ])->values();
            $data['history'] = $anticipo->history->sortByDesc('id')->map(fn (AnticipoHistory $h) => [
                'id' => $h->id,
                'action' => $h->action,
                'stage' => $h->stage,
                'stage_label' => AnticipoWorkflow::stageLabel($h->stage),
                'comment' => $h->comment,
                'file_name' => $h->file_name,
                'user' => $h->user?->name,
                'created_at' => $h->created_at?->toIso8601String(),
            ])->values();
        }

        return $data;
    }
}
