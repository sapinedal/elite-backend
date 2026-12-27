<?php

namespace App\Http\Modules\Obra\Models;

use App\Http\Modules\Auditoria\Concerns\Auditable;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Corte mensual del comparativo de gerencia de un centro de costos. */
class CostComparison extends Model
{
    use Auditable;

    protected $table = 'cost_comparisons';

    protected $fillable = ['tower_id', 'period', 'source_path', 'data', 'created_by'];

    protected $casts = ['period' => 'date:Y-m-d', 'data' => 'array'];

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'obra'; }

    public function auditNoun(): string { return 'el comparativo de gerencia'; }

    public function auditLabel(): string { return $this->period?->format('Y-m') ?? ''; }

    public function auditFieldLabels(): array { return ['period' => 'Mes', 'source_path' => 'Archivo']; }

    public function auditContext(): array { return ['project_id' => $this->tower?->project_id, 'tower_id' => $this->tower_id]; }
}
