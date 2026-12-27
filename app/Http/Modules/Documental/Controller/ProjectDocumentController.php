<?php

namespace App\Http\Modules\Documental\Controller;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveActiveProject;
use App\Http\Modules\Configuracion\Models\Project;
use App\Http\Modules\Documental\Models\ProjectDocumentLink;
use App\Http\Modules\Documental\Service\ProjectDocumentCatalog;
use App\Http\Modules\Documental\Service\ProjectDocumentDetector;
use App\Http\Modules\Documental\Service\ProjectDocumentService;
use App\Http\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Menú de documentos del proyecto activo.
 */
class ProjectDocumentController extends Controller
{
    public function __construct(private ProjectDocumentService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->menu($this->projectId($request), $request->user())]);
    }

    public function policies(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->contractorPolicies($this->projectId($request))]);
    }

    /** Personas que se pueden elegir como único editor. */
    public function editors(Request $request): JsonResponse
    {
        $projectId = $this->projectId($request);

        return response()->json(['data' => User::orderBy('name')->get()
            ->filter(fn (User $u) => $u->can('documental.ver') && $u->canAccessProject($projectId))
            ->map->only(['id', 'name'])->values()]);
    }

    public function suggestions(Request $request, ProjectDocumentDetector $detector): JsonResponse
    {
        return response()->json(['data' => $detector->detect(Project::findOrFail($this->projectId($request)), $request->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        $projectId = $this->projectId($request);
        $link = $this->service->save($projectId, $request->validate($this->rules($projectId)), $request->user());

        return response()->json(['message' => 'Ruta agregada.', 'data' => $this->service->present($link)], 201);
    }

    public function storeMany(Request $request): JsonResponse
    {
        $projectId = $this->projectId($request);
        $data = $request->validate(['links' => 'required|array|min:1|max:200'] + $this->rules($projectId, 'links.*.'));
        $count = $this->service->saveMany($projectId, $data['links'], $request->user());

        return response()->json(['message' => "Se agregaron {$count} ruta(s) al menú."], 201);
    }

    public function update(Request $request, ProjectDocumentLink $link): JsonResponse
    {
        $projectId = $this->projectId($request);
        abort_if($link->project_id !== $projectId, 404);
        $link = $this->service->save($projectId, $request->validate($this->rules($projectId)), $request->user(), $link);

        return response()->json(['message' => 'Ruta actualizada.', 'data' => $this->service->present($link)]);
    }

    public function destroy(Request $request, ProjectDocumentLink $link): JsonResponse
    {
        abort_if($link->project_id !== $this->projectId($request), 404);
        $link->delete();

        return response()->json(['message' => 'Ruta quitada del menú. Los archivos no se modificaron.']);
    }

    private function rules(int $projectId, string $prefix = ''): array
    {
        return [
            "{$prefix}module" => ['required', Rule::in(array_keys(ProjectDocumentCatalog::MODULES))],
            "{$prefix}label" => 'required|string|max:150',
            "{$prefix}kind" => 'required|in:folder,file,url',
            "{$prefix}target" => 'required|string|max:1024',
            "{$prefix}tower_id" => ['nullable', 'integer', Rule::exists('towers', 'id')->where('project_id', $projectId)],
            "{$prefix}editor_user_id" => 'nullable|integer|exists:users,id',
        ];
    }

    private function projectId(Request $request): int
    {
        $id = $request->attributes->get(ResolveActiveProject::ATTRIBUTE);
        abort_if(!$id, 422, 'Elige un proyecto en el encabezado para ver sus documentos.');

        return $id;
    }
}
