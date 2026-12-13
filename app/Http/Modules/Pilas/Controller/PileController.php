<?php

namespace App\Http\Modules\Pilas\Controller;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveActiveProject;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Pilas\Models\PileProgressLog;
use App\Http\Modules\Pilas\Service\PileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Módulo Técnico › Seguimiento de pilas.
 */
class PileController extends Controller
{
    public function __construct(private PileService $service)
    {
    }

    /** Torres (centros de costos) disponibles para el usuario. */
    public function towers(Request $request): JsonResponse
    {
        $active = $request->attributes->get(ResolveActiveProject::ATTRIBUTE);

        return response()->json(['data' => $this->service->towersFor($request->user(), $active)]);
    }

    /** Planta, perfil, pilas con sus indicadores y KPIs generales de la torre. */
    public function tower(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);

        return response()->json(['data' => $this->service->towerDashboard($tower->load('project:id,name,code'))]);
    }

    public function pile(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);

        return response()->json(['data' => $this->service->pileDetail($pile)]);
    }

    // ---------------------------------------------------------------- Avance

    public function storeProgress(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'mode' => ['required', Rule::in(['final', 'delta'])],
            'value' => 'required|numeric|min:0.01|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        $this->service->addProgress($pile, $data, $request->user());

        return response()->json(['message' => 'Avance registrado.', 'data' => $this->service->pileDetail($pile->fresh())], 201);
    }

    /** Planilla de fin de jornada: la cota de varias pilas en un solo envío. */
    public function storeBatch(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'entries' => 'required|array|min:1',
            'entries.*.pile_id' => 'required|integer',
            'entries.*.depth_end' => 'required|numeric|min:0.01|max:100',
            'entries.*.notes' => 'nullable|string|max:2000',
        ]);

        $saved = $this->service->addBatch($tower, $data['date'], $data['entries'], $request->user());

        return response()->json(['message' => "Se registró el avance de {$saved} pila(s)."], 201);
    }

    public function updateProgress(Request $request, PileProgressLog $log): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $log->pile->tower);
        $data = $request->validate([
            'date' => 'sometimes|date_format:Y-m-d|before_or_equal:today',
            'depth_end' => 'sometimes|numeric|min:0.01|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        $this->service->updateProgress($log, $data);

        return response()->json(['message' => 'Registro corregido.', 'data' => $this->service->pileDetail($log->pile->fresh())]);
    }

    public function destroyProgress(Request $request, PileProgressLog $log): JsonResponse
    {
        $pile = $log->pile;
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $this->service->deleteProgress($log);

        return response()->json(['message' => 'Registro eliminado.', 'data' => $this->service->pileDetail($pile->fresh())]);
    }

    // ---------------------------------------------------------------- Vaciado

    public function storePour(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'actual_volume' => 'required|numeric|min:0.1|max:500',
            'fc' => 'nullable|string|max:50',
            'slump' => 'nullable|string|max:50',
            'remision' => 'nullable|string|max:100',
            'supplier' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:2000',
        ]);

        $this->service->registerPour($pile, $data, $request->user());

        return response()->json(['message' => 'Vaciado registrado.', 'data' => $this->service->pileDetail($pile->fresh())], 201);
    }

    public function destroyPour(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $this->service->deletePour($pile);

        return response()->json(['message' => 'Vaciado eliminado.', 'data' => $this->service->pileDetail($pile->fresh())]);
    }

    // ---------------------------------------------------------------- Parametrización

    public function updatePile(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $data = $request->validate([
            'name' => 'sometimes|nullable|string|max:255',
            'type' => 'sometimes|nullable|string|max:20',
            'shaft_d' => 'sometimes|numeric|min:0.1|max:10',
            'bell_d' => 'sometimes|nullable|numeric|min:0.1|max:10',
            'casing_d' => 'sometimes|nullable|numeric|min:0.1|max:10',
            'target_depth' => 'sometimes|numeric|min:0.5|max:100',
            'bell_start_depth' => 'sometimes|numeric|min:0|max:100',
        ]);

        $this->service->updatePile($pile, $data);

        return response()->json(['message' => 'Pila actualizada.', 'data' => $this->service->pileDetail($pile->fresh())]);
    }

    public function applyDepths(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $data = $request->validate([
            'target_depth' => 'required|numeric|min:0.5|max:100',
            'bell_start_depth' => 'required|numeric|min:0|max:100',
        ]);

        $count = $this->service->applyDepthsToAll($tower, (float) $data['target_depth'], (float) $data['bell_start_depth']);

        return response()->json(['message' => "Se actualizaron {$count} pilas."]);
    }

    public function updateStrata(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $data = $request->validate([
            'strata' => 'present|array|max:30',
            'strata.*.name' => 'required|string|max:100',
            'strata.*.depth_start' => 'required|numeric|min:0|max:100',
            'strata.*.depth_end' => 'required|numeric|min:0|max:100',
            'strata.*.color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'strata.*.pattern' => ['nullable', Rule::in(['clay', 'gravel', 'rock', 'sand'])],
        ]);

        $strata = $this->service->replaceStrata($tower, $data['strata']);

        return response()->json(['message' => 'Perfil geotécnico actualizado.', 'data' => $strata]);
    }

    public function loadTemplate(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $data = $request->validate(['template' => ['required', Rule::in(array_keys(PileService::TEMPLATES))]]);

        $count = $this->service->loadTemplate($tower, $data['template']);

        return response()->json(['message' => "Se cargaron {$count} pilas a {$tower->name}."], 201);
    }
}
