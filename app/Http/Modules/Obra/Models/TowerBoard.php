<?php

namespace App\Http\Modules\Obra\Models;

use App\Http\Modules\Auditoria\Concerns\Auditable;
use App\Http\Modules\Configuracion\Models\Tower;
use Illuminate\Database\Eloquent\Model;

/** Datos del tablero resumen que se registran a mano: presupuesto, y valor y meta de los indicadores. */
class TowerBoard extends Model
{
    use Auditable;

    protected $fillable = ['tower_id', 'budget', 'indicators'];

    protected $casts = ['budget' => 'array', 'indicators' => 'array'];

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'obra'; }

    public function auditNoun(): string { return 'los datos del tablero'; }

    public function auditLabel(): string { return (string) $this->tower?->name; }

    public function auditFieldLabels(): array { return ['budget' => 'Presupuesto', 'indicators' => 'Indicadores']; }

    public function auditContext(): array { return ['project_id' => $this->tower?->project_id, 'tower_id' => $this->tower_id]; }
}
