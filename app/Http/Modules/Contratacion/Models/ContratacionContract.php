<?php

namespace App\Http\Modules\Contratacion\Models;

use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Ftra\Models\FtraContractor;
use App\Http\Modules\Juridica\Models\ContractType;
use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ContratacionContract extends Model
{
    use \App\Http\Modules\Auditoria\Concerns\Auditable;

    use SoftDeletes;

    protected $table = 'contratacion_contracts';

    public const STATUS_POR_INICIAR = 'Por iniciar';
    public const STATUS_EN_EJECUCION = 'En ejecución';
    public const STATUS_SUSPENDIDO = 'Suspendido';
    public const STATUS_TERMINADO = 'Terminado';
    public const STATUS_LIQUIDADO = 'Liquidado';

    public const STATUSES = [
        self::STATUS_POR_INICIAR,
        self::STATUS_EN_EJECUCION,
        self::STATUS_SUSPENDIDO,
        self::STATUS_TERMINADO,
        self::STATUS_LIQUIDADO,
    ];

    protected $fillable = [
        'project_id',
        'tower_id',
        'contract_type_id',
        'contractor_id',
        'contract_code',
        'consecutive',
        'contractor_name',
        'object',
        'signed_at',
        'start_act_date',
        'estimated_end_date',
        'status',
        's3_path',
        'created_by',
    ];

    protected $casts = [
        'signed_at' => 'date:Y-m-d',
        'start_act_date' => 'date:Y-m-d',
        'estimated_end_date' => 'date:Y-m-d',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function tower()
    {
        return $this->belongsTo(Tower::class, 'tower_id');
    }

    public function contractType()
    {
        return $this->belongsTo(ContractType::class, 'contract_type_id');
    }

    /**
     * Proveedor del contrato. contractor_name sigue siendo el nombre de la carpeta en S3.
     */
    public function contractor()
    {
        return $this->belongsTo(FtraContractor::class, 'contractor_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function policies()
    {
        return $this->hasMany(ContratacionPolicy::class, 'contract_id')->orderBy('expires_at');
    }

    /**
     * Carpetas de S3 vinculadas por tipo de documento (una por tipo)
     */
    public function folderLinks()
    {
        return $this->hasMany(ContratacionContractFolder::class, 'contract_id');
    }

    public function documents()
    {
        return $this->hasMany(ContratacionDocument::class, 'contract_id')->orderBy('folder')->orderBy('name');
    }

    /**
     * Limita a los proyectos a los que el usuario tiene acceso (todos si tiene proyectos.ver_todos).
     */
    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        $projectIds = $user->accessibleProjectIds();

        return $projectIds === null ? $query : $query->whereIn('project_id', $projectIds);
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'contratacion'; }

    public function auditNoun(): string { return 'el contrato'; }

    public function auditLabel(): string { return trim(($this->contract_code ?: "#{$this->id}") . ' · ' . $this->contractor_name, ' ·'); }

    public function auditFieldLabels(): array
    {
        return [
            'contract_code' => 'Código', 'consecutive' => 'Consecutivo', 'contractor_name' => 'Contratista', 'object' => 'Objeto',
            'tower_id' => 'Frente / torre', 'contract_type_id' => 'Tipo de contrato', 'signed_at' => 'Fecha de firma',
            'start_act_date' => 'Acta de inicio', 'estimated_end_date' => 'Fin estimado', 'status' => 'Estado',
        ];
    }

    public function auditFormat(string $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($field) {
            'tower_id' => Tower::whereKey($value)->value('name') ?? "#{$value}",
            'contract_type_id' => ContractType::whereKey($value)->value('name') ?? "#{$value}",
            default => null,
        };
    }

    public function auditContext(): array { return ['project_id' => $this->project_id, 'tower_id' => $this->tower_id]; }
}
