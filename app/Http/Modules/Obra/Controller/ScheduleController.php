<?php

namespace App\Http\Modules\Obra\Controller;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveActiveProject;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\ScheduleActivity;
use App\Http\Modules\Obra\Service\ScheduleExportService;
use App\Http\Modules\Obra\Service\ScheduleService;
use App\Http\Modules\Pilas\Service\PileService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Módulo Técnico › Programación de obra (Gantt).
 */
class ScheduleController extends Controller
{
    public function __construct(private ScheduleService $service, private PileService $towers)
    {
    }

    public function towers(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->towers->towersFor($request->user(), $request->attributes->get(ResolveActiveProject::ATTRIBUTE))]);
    }

    public function show(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);

        return response()->json(['data' => $this->service->dashboard($tower)]);
    }

    public function options(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);

        return response()->json(['data' => $this->service->options($tower)]);
    }

    public function store(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $this->service->save($tower, $this->validated($request), $request->user());

        return response()->json(['message' => 'Actividad creada.', 'data' => $this->service->dashboard($tower)], 201);
    }

    public function update(Request $request, ScheduleActivity $activity): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $activity->tower);
        $this->service->save($activity->tower, $this->validated($request), $request->user(), $activity);

        return response()->json(['message' => 'Actividad actualizada.', 'data' => $this->service->dashboard($activity->tower)]);
    }

    public function destroy(Request $request, ScheduleActivity $activity): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $activity->tower);
        $this->service->delete($activity, $request->user());

        return response()->json(['message' => 'Actividad eliminada.', 'data' => $this->service->dashboard($activity->tower)]);
    }

    public function export(Request $request, Tower $tower, ScheduleExportService $export)
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $format = $request->validate(['format' => ['required', Rule::in(['xlsx', 'pdf'])]])['format'];
        $name = 'Programacion de obra ' . now('America/Bogota')->toDateString() . ".{$format}";

        if ($format === 'pdf') {
            return Pdf::loadView('pdf.programacion', $export->pdfData($tower))->setPaper('letter', 'landscape')->download($name);
        }
        $book = $export->spreadsheet($tower);

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'chapter' => 'nullable|string|max:120',
            'type' => ['required', Rule::in([ScheduleActivity::TYPE_ACTIVITY, ScheduleActivity::TYPE_MILESTONE])],
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'exclude_if:type,milestone|required|date_format:Y-m-d|after_or_equal:start_date',
            'responsible_id' => 'nullable|integer',
            'progress' => 'sometimes|integer|min:0|max:100',
            'notes' => 'nullable|string|max:2000',
            'predecessor_ids' => 'present|array',
            'predecessor_ids.*' => 'integer',
            'task_ids' => 'present|array',
            'task_ids.*' => 'integer',
            'create_task' => 'sometimes|boolean',
            'shift_successors' => 'sometimes|boolean',
        ], ['end_date.after_or_equal' => 'La fecha de fin no puede ser anterior a la de inicio.']);
    }
}
