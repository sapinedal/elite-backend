<?php

namespace App\Http\Modules\Obra\Models;

use App\Http\Modules\Auditoria\Concerns\Auditable;
use App\Http\Modules\Configuracion\Models\Tower;
use Illuminate\Database\Eloquent\Model;

/** Memoria de cantidades de un centro de costos y su estado frente al APU. */
class QuantityMemory extends Model
{
    use Auditable;

    public const STATUSES = ['conforme', 'por_confirmar', 'apoyo'];

    protected $fillable = ['tower_id', 'name', 'path', 'status'];

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'obra'; }

    public function auditNoun(): string { return 'la memoria de cantidades'; }

    public function auditLabel(): string { return (string) $this->name; }

    public function auditFieldLabels(): array { return ['name' => 'Nombre', 'path' => 'Archivo', 'status' => 'Estado']; }

    public function auditContext(): array { return ['project_id' => $this->tower?->project_id, 'tower_id' => $this->tower_id]; }
}
