<?php

namespace App\Http\Modules\Obra\Models;

use App\Http\Modules\Auditoria\Concerns\Auditable;
use App\Http\Modules\Configuracion\Models\Project;
use Illuminate\Database\Eloquent\Model;

/** Punto de la «Ruta al 100 %» del proyecto. */
class RoadmapItem extends Model
{
    use Auditable;

    public const STATUSES = ['listo', 'en_curso', 'por_desarrollar'];

    protected $fillable = ['project_id', 'title', 'status'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'obra'; }

    public function auditNoun(): string { return 'el punto de la ruta al 100 %'; }

    public function auditLabel(): string { return (string) $this->title; }

    public function auditFieldLabels(): array { return ['title' => 'Nombre', 'status' => 'Estado']; }

    public function auditContext(): array { return ['project_id' => $this->project_id]; }
}
