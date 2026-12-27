<?php

namespace App\Http\Modules\Obra\Controller;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveActiveProject;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\CostComparison;
use App\Http\Modules\Obra\Service\CostComparisonService;
use App\Http\Modules\Pilas\Service\PileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Comparativo gerencia por centro de costos. */
class CostComparisonController extends Controller
{
    public function __construct(private CostComparisonService $service, private PileService $towers)
    {
    }

    public function towers(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->towers->towersFor($request->user(), $request->attributes->get(ResolveActiveProject::ATTRIBUTE))]);
    }

    public function show(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $data = $request->validate(['period' => 'nullable|date_format:Y-m']);

        return response()->json(['data' => $this->service->show($tower, $data['period'] ?? null)]);
    }

    public function store(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $data = $request->validate(['period' => 'required|date_format:Y-m', 'path' => 'required|string|max:1024']);
        $this->service->load($tower, $data['period'], $data['path'], $request->user());

        return response()->json(['message' => 'Comparativo actualizado.', 'data' => $this->service->show($tower, $data['period'])]);
    }

    public function destroy(Request $request, CostComparison $cut): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $cut->tower);
        $cut->delete();

        return response()->json(['message' => 'Corte eliminado.', 'data' => $this->service->show($cut->tower, null)]);
    }
}
