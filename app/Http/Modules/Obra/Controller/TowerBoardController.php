<?php

namespace App\Http\Modules\Obra\Controller;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveActiveProject;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\QuantityMemory;
use App\Http\Modules\Obra\Models\RoadmapItem;
use App\Http\Modules\Obra\Service\TowerBoardService;
use App\Http\Modules\Pilas\Service\PileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Módulo Técnico › Tablero resumen de la torre. */
class TowerBoardController extends Controller
{
    public function __construct(private TowerBoardService $service, private PileService $towers)
    {
    }

    public function towers(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->towers->towersFor($request->user(), $request->attributes->get(ResolveActiveProject::ATTRIBUTE))]);
    }

    public function show(Request $request, Tower $tower): JsonResponse
    {
        return $this->board($request, $tower);
    }

    public function settings(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $data = $request->validate([
            'budget' => 'nullable|array',
            'budget.value' => 'nullable|numeric|min:0',
            'budget.version' => 'nullable|string|max:150',
            'budget.supplies' => 'nullable|integer|min:0',
            'budget.chapters' => 'nullable|integer|min:0',
            'indicators' => 'present|array',
            'indicators.*.value' => 'nullable|numeric',
            'indicators.*.target' => 'nullable|numeric',
            'indicators.*.limit' => 'nullable|numeric',
            'indicators.*.note' => 'nullable|string|max:150',
        ]);
        $this->service->saveSettings($tower, $data, $request->user());

        return $this->board($request, $tower, 'Datos del tablero guardados.');
    }

    public function storeMemory(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $this->service->saveMemory($tower, $this->memory($request), $request->user());

        return $this->board($request, $tower, 'Memoria agregada.');
    }

    public function updateMemory(Request $request, QuantityMemory $memory): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $memory->tower);
        $this->service->saveMemory($memory->tower, $this->memory($request), $request->user(), $memory);

        return $this->board($request, $memory->tower, 'Memoria actualizada.');
    }

    public function destroyMemory(Request $request, QuantityMemory $memory): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $memory->tower);
        $memory->delete();

        return $this->board($request, $memory->tower, 'Memoria quitada.');
    }

    public function storeRoadmap(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        RoadmapItem::create([...$this->roadmap($request), 'project_id' => $tower->project_id]);

        return $this->roadmapOf($tower->project_id);
    }

    public function updateRoadmap(Request $request, RoadmapItem $item): JsonResponse
    {
        $this->assertProject($request, $item);
        $item->update($this->roadmap($request));

        return $this->roadmapOf($item->project_id);
    }

    public function destroyRoadmap(Request $request, RoadmapItem $item): JsonResponse
    {
        $this->assertProject($request, $item);
        $item->delete();

        return $this->roadmapOf($item->project_id);
    }

    private function board(Request $request, Tower $tower, ?string $message = null): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);

        return response()->json(['message' => $message, 'data' => $this->service->show($tower, $request->user())]);
    }

    private function roadmapOf(int $projectId): JsonResponse
    {
        return response()->json(['data' => RoadmapItem::where('project_id', $projectId)->orderBy('id')->get(['id', 'title', 'status'])]);
    }

    private function assertProject(Request $request, RoadmapItem $item): void
    {
        abort_unless($request->user()->canAccessProject((int) $item->project_id), 403, 'No tienes acceso a este proyecto.');
    }

    private function memory(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:150', 'path' => 'required|string|max:1024', 'status' => ['required', Rule::in(QuantityMemory::STATUSES)]]);
    }

    private function roadmap(Request $request): array
    {
        return $request->validate(['title' => 'required|string|max:200', 'status' => ['required', Rule::in(RoadmapItem::STATUSES)]]);
    }
}
