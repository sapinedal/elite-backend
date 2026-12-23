<?php

namespace App\Http\Modules\Obra\Controller;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveActiveProject;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\SiteLog;
use App\Http\Modules\Obra\Models\SiteLogAttachment;
use App\Http\Modules\Obra\Service\SiteLogService;
use App\Http\Modules\Pilas\Service\PileService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Módulo Técnico › Bitácora de obra.
 */
class SiteLogController extends Controller
{
    public function __construct(private SiteLogService $service, private PileService $towers)
    {
    }

    public function towers(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->towers->towersFor($request->user(), $request->attributes->get(ResolveActiveProject::ATTRIBUTE))]);
    }

    public function index(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);

        return response()->json($this->service->list($tower, $data['from'] ?? null, $data['to'] ?? null));
    }

    public function news(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);

        return response()->json(['data' => $this->service->news($tower)]);
    }

    public function store(Request $request, Tower $tower): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $log = $this->service->save($tower, $this->validated($request), $request->user());

        return response()->json(['message' => 'Registro guardado en la bitácora.', 'data' => $this->service->present($log)], 201);
    }

    public function update(Request $request, SiteLog $log): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $log->tower);
        $log = $this->service->save($log->tower, $this->validated($request), $request->user(), $log);

        return response()->json(['message' => 'Registro actualizado.', 'data' => $this->service->present($log)]);
    }

    public function destroy(Request $request, SiteLog $log): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $log->tower);
        $this->service->delete($log);

        return response()->json(['message' => 'Registro eliminado.']);
    }

    public function attach(Request $request, SiteLog $log): JsonResponse
    {
        $this->towers->assertTowerAccess($request->user(), $log->tower);
        $request->validate(['file' => 'required|file|max:20480|mimes:jpg,jpeg,png,webp,heic,heif,pdf,doc,docx,xls,xlsx']);
        $this->service->attach($log, $request->file('file'), $request->user());

        return response()->json(['message' => 'Archivo adjuntado.', 'data' => $this->service->present($log->fresh())], 201);
    }

    public function detach(Request $request, SiteLogAttachment $attachment): JsonResponse
    {
        $log = $attachment->log;
        $this->towers->assertTowerAccess($request->user(), $log->tower);
        $this->service->detach($attachment);

        return response()->json(['message' => 'Archivo eliminado.', 'data' => $this->service->present($log->fresh())]);
    }

    public function pdf(Request $request, Tower $tower)
    {
        $this->towers->assertTowerAccess($request->user(), $tower);
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);
        $max = config('bitacora_obra.pdf_max_days');
        if (Carbon::parse($data['from'])->diffInDays($data['to']) + 1 > $max) {
            throw ValidationException::withMessages(['to' => "El PDF admite hasta {$max} días. Elige un rango más corto."]);
        }

        return Pdf::loadView('pdf.bitacora_obra', [
            'tower' => $tower->load('project:id,name'),
            'from' => $data['from'],
            'to' => $data['to'],
            'entries' => $this->service->forPdf($tower, $data['from'], $data['to']),
        ])->setPaper('letter')->download("Bitacora de obra {$data['from']} a {$data['to']}.pdf");
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . now('America/Bogota')->toDateString()],
            'weather' => ['nullable', Rule::in(array_keys(SiteLog::WEATHER))],
            'personnel' => 'nullable|array|max:40',
            'personnel.*.role' => 'required|string|max:100',
            'personnel.*.count' => 'required|integer|min:1|max:5000',
            'activities' => 'required|string|max:10000',
            'news' => 'nullable|string|max:5000',
            'observations' => 'nullable|string|max:5000',
        ], [
            'date.before_or_equal' => 'No se puede registrar la bitácora de un día futuro.',
            'activities.required' => 'Describe las actividades del día.',
        ]);

        return [...['weather' => null, 'personnel' => [], 'news' => null, 'observations' => null], ...$data];
    }
}
