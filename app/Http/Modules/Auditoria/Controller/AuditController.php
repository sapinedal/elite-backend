<?php

namespace App\Http\Modules\Auditoria\Controller;

use App\Http\Controllers\Controller;
use App\Http\Modules\Auditoria\Models\AuditLog;
use App\Http\Modules\Auditoria\Service\AuditService;
use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Contratacion\Models\ContratacionContract;
use App\Http\Modules\Pilas\Models\Pile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Historial de auditoría por proyecto, centro de costos (torre), pila y contrato.
 * Los permisos de ver cada módulo se validan en las rutas; aquí, el acceso al proyecto.
 */
class AuditController extends Controller
{
    private function assertProject(Request $request, ?int $projectId): void
    {
        abort_unless($projectId && $request->user()->canAccessProject($projectId), 403, 'No tienes acceso a este proyecto.');
    }

    /** Todo lo ocurrido en el proyecto: configuración, centros de costos, contratos, pilas… */
    public function project(Request $request, Project $project): JsonResponse
    {
        $this->assertProject($request, $project->id);
        $query = AuditLog::query()->where('project_id', $project->id);
        if ($module = $request->query('module')) {
            $query->where('module', $module);
        }

        return response()->json(AuditService::paginate($query, $request));
    }

    /** Todo lo ocurrido en el centro de costos; con ?module=pilas solo el seguimiento de pilas. */
    public function tower(Request $request, Tower $tower): JsonResponse
    {
        $this->assertProject($request, (int) $tower->project_id);
        $query = AuditLog::query()->where('tower_id', $tower->id);
        if ($module = $request->query('module')) {
            $query->where('module', $module);
        }

        return response()->json(AuditService::paginate($query, $request));
    }

    public function pilesOfTower(Request $request, Tower $tower): JsonResponse
    {
        $this->assertProject($request, (int) $tower->project_id);

        return response()->json(AuditService::paginate(AuditLog::query()->where('tower_id', $tower->id)->where('module', 'pilas'), $request));
    }

    public function pile(Request $request, Pile $pile): JsonResponse
    {
        $this->assertProject($request, (int) $pile->tower?->project_id);

        return response()->json(AuditService::paginate(AuditService::forSubject($pile), $request));
    }

    /** Flujo del contrato: creación, cambios de datos y estado, pólizas, documentos y carpetas. */
    public function contract(Request $request, int $contract): JsonResponse
    {
        $model = ContratacionContract::withTrashed()->findOrFail($contract);
        $this->assertProject($request, (int) $model->project_id);

        return response()->json(AuditService::paginate(AuditService::forSubject($model), $request));
    }
}
