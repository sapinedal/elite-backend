<?php

namespace App\Http\Modules\Documental\Models;

use App\Http\Modules\Auditoria\Concerns\Auditable;
use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Opción del menú de documentos: a qué carpeta, archivo o enlace lleva cada módulo de un proyecto.
 */
class ProjectDocumentLink extends Model
{
    use Auditable;

    protected $table = 'project_document_links';

    protected $fillable = ['project_id', 'tower_id', 'module', 'label', 'kind', 'target', 'sort_order', 'editor_user_id', 'created_by'];

    protected $casts = ['sort_order' => 'integer'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function tower()
    {
        return $this->belongsTo(Tower::class);
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'editor_user_id');
    }

    // ---------------------------------------------------------------- Auditoría

    public function auditModule(): string { return 'documental'; }

    public function auditNoun(): string { return 'la ruta de documentos'; }

    public function auditLabel(): string { return (string) $this->label; }

    public function auditFieldLabels(): array
    {
        return [
            'label' => 'Nombre', 'module' => 'Módulo', 'kind' => 'Tipo', 'target' => 'Ubicación',
            'tower_id' => 'Centro de costos', 'editor_user_id' => 'Único editor',
        ];
    }

    public function auditContext(): array { return ['project_id' => $this->project_id, 'tower_id' => $this->tower_id]; }
}
