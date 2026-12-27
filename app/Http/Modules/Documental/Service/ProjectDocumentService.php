<?php

namespace App\Http\Modules\Documental\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Contratacion\Models\ContratacionPolicy;
use App\Http\Modules\Documental\Models\ProjectDocumentLink;
use App\Http\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Menú de documentos del proyecto. El acceso a carpetas y archivos lo siguen decidiendo las reglas del repositorio:
 * lo que un usuario no puede leer no le aparece en el menú.
 */
class ProjectDocumentService
{
    public function __construct(private DocumentalService $documental)
    {
    }

    public function menu(int $projectId, User $user): array
    {
        $this->documental->setActiveProject($projectId);
        $links = ProjectDocumentLink::with(['tower:id,name', 'editor:id,name'])->where('project_id', $projectId)
            ->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (ProjectDocumentLink $link) => $link->kind === 'url' || $this->documental->getUserPermissionsForPath($user, $link->target)['can_read'])
            ->groupBy('module');

        return [
            'towers' => Tower::where('project_id', $projectId)->orderBy('name')->get(['id', 'name']),
            'modules' => collect(ProjectDocumentCatalog::MODULES)->map(fn (array $info, string $key) => [
                'key' => $key,
                'label' => $info[0],
                'description' => $info[1],
                'links' => ($links[$key] ?? collect())->map(fn (ProjectDocumentLink $link) => $this->present($link))->values(),
            ])->values(),
        ];
    }

    public function present(ProjectDocumentLink $link): array
    {
        return [
            'id' => $link->id,
            'module' => $link->module,
            'label' => $link->label,
            'kind' => $link->kind,
            'target' => $link->target,
            'tower' => $link->tower?->only(['id', 'name']),
            'editor' => $link->editor?->only(['id', 'name']),
        ];
    }

    public function save(int $projectId, array $data, User $user, ?ProjectDocumentLink $link = null): ProjectDocumentLink
    {
        $data = $this->checked($projectId, $data, $user);
        $link ??= new ProjectDocumentLink([
            'project_id' => $projectId,
            'created_by' => $user->id,
            'sort_order' => (int) ProjectDocumentLink::where('project_id', $projectId)->where('module', $data['module'])->max('sort_order') + 1,
        ]);
        $link->fill($data)->save();
        $this->documental->forgetLocks();

        return $link->load(['tower:id,name', 'editor:id,name']);
    }

    /** Guarda varias rutas detectadas; si una falla no se guarda ninguna. */
    public function saveMany(int $projectId, array $links, User $user): int
    {
        DB::transaction(function () use ($projectId, $links, $user) {
            foreach ($links as $data) {
                $this->save($projectId, $data, $user);
            }
        });

        return count($links);
    }

    private function checked(int $projectId, array $data, User $user): array
    {
        if ($data['kind'] === 'url') {
            if (!preg_match('#^https://[^\s]+$#i', $data['target'])) {
                throw ValidationException::withMessages(['target' => 'El enlace debe empezar por https://']);
            }
            // Quién puede editar un cuadro de Google se define en Google, no aquí
            $data['editor_user_id'] = null;

            return $data;
        }

        $this->documental->setActiveProject($projectId);
        $data['target'] = $this->documental->normalizePath($data['target']);
        $disk = $this->documental->getDisk();
        $exists = $data['target'] !== '' && ($data['kind'] === 'folder' ? $disk->directoryExists($data['target']) : $disk->exists($data['target']));
        if (!$exists || !$this->documental->getUserPermissionsForPath($user, $data['target'])['can_read']) {
            throw ValidationException::withMessages(['target' => "No existe en el repositorio de este proyecto: {$data['target']}"]);
        }

        return $data;
    }

    /** Vencimientos de las pólizas de contratistas registradas en los contratos del proyecto. */
    public function contractorPolicies(int $projectId): Collection
    {
        return ContratacionPolicy::query()
            ->whereHas('contract', fn ($q) => $q->where('project_id', $projectId))
            ->with(['contract.tower:id,name', 'contract.contractor:id,name'])
            ->orderBy('expires_at')
            ->get()
            ->map(function (ContratacionPolicy $policy) {
                $days = $policy->daysToExpire();

                return [
                    'id' => $policy->id,
                    'type' => $policy->policy_type,
                    'number' => $policy->policy_number,
                    'insurer' => $policy->insurer,
                    'expires_at' => $policy->expires_at->toDateString(),
                    'days' => $days,
                    // Un contrato que termina antes no necesita renovar la póliza
                    'status' => match (true) {
                        $policy->renewalNotNeeded() => 'sin_renovacion',
                        $days < 0 => 'vencida',
                        $days <= 30 => 'por_vencer',
                        default => 'vigente',
                    },
                    'contract' => ['id' => $policy->contract->id, 'code' => $policy->contract->contract_code, 'object' => $policy->contract->object, 'status' => $policy->contract->status],
                    'contractor' => $policy->contract->contractor?->name ?? $policy->contract->contractor_name,
                    'tower' => $policy->contract->tower?->only(['id', 'name']),
                ];
            });
    }
}
