<?php

namespace App\Http\Modules\Pilas\Controller;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveActiveProject;
use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Pilas\Models\PileMaterial;
use App\Http\Modules\Pilas\Models\PileProgressLog;
use App\Http\Modules\Pilas\Service\PileExportService;
use App\Http\Modules\Pilas\Service\PileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    /** Excel (tabla maestra, avances diarios y vaciados) o CSV de la tabla maestra. */
    public function export(Request $request, Tower $tower, PileExportService $export): StreamedResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $format = $request->validate(['format' => ['sometimes', Rule::in(['xlsx', 'csv'])]])['format'] ?? 'xlsx';
        $name = "Seguimiento de pilas {$tower->name} " . now('America/Bogota')->toDateString() . ".{$format}";
        $name = str_replace(['/', '\\'], '-', $name);

        if ($format === 'csv') {
            $csv = $export->csv($tower);

            return response()->streamDownload(fn () => print($csv), $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        $book = $export->spreadsheet($tower);

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    // ---------------------------------------------------------------- Avance

    public function storeProgress(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            // none: jornada sin metros excavados (solo con permiso y con nota)
            'mode' => ['required', Rule::in(['final', 'delta', 'none'])],
            'value' => 'exclude_if:mode,none|required|numeric|min:0.01|max:100',
            'notes' => 'nullable|string|max:2000|required_if:mode,none',
            ...$this->logFieldRules(),
        ], ['notes.required_if' => 'Escribe una nota explicando por qué no hubo avance.']);
        if ($data['mode'] === 'none') {
            abort_unless($request->user()->can('pilas.sin_avance'), 403, 'No tienes permiso para registrar jornadas sin avance.');
        }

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
            'depth_end' => 'sometimes|numeric|min:0|max:100',
            'notes' => 'nullable|string|max:2000',
            ...$this->logFieldRules(),
        ]);
        // Una jornada que queda sin avance requiere el permiso y una nota
        $noAdvance = round((float) ($data['depth_end'] ?? $log->depth_end) - (float) $log->depth_start, 2) <= 0;
        if ($noAdvance) {
            abort_unless($request->user()->can('pilas.sin_avance'), 403, 'No tienes permiso para registrar jornadas sin avance.');
            if (trim((string) (array_key_exists('notes', $data) ? $data['notes'] : $log->notes)) === '') {
                throw \Illuminate\Validation\ValidationException::withMessages(['notes' => 'Escribe una nota explicando por qué no hubo avance.']);
            }
        }

        $this->service->updateProgress($log, $data);

        return response()->json(['message' => 'Registro corregido.', 'data' => $this->service->pileDetail($log->pile->fresh())]);
    }

    /** Material encontrado, desembombe de piedra, pulgadas de minería, mochos (con soporte si los hubo) y foto opcional. */
    private function logFieldRules(): array
    {
        return [
            'material_id' => 'sometimes|nullable|integer|exists:pile_materials,id',
            'stone_removal' => 'sometimes|nullable|numeric|min:0|max:100000',
            'mining_inches' => 'sometimes|nullable|numeric|min:0|max:100000',
            'mochos' => 'sometimes|boolean',
            'support' => 'nullable|file|max:20480|mimes:pdf,jpg,jpeg,png,webp,heic,heif,doc,docx,xls,xlsx',
            // Foto opcional de la jornada
            'photo' => 'nullable|file|max:20480|mimes:jpg,jpeg,png,webp,heic,heif',
            'remove_photo' => 'sometimes|boolean',
        ];
    }

    public function destroyProgress(Request $request, PileProgressLog $log): JsonResponse
    {
        $pile = $log->pile;
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $this->service->deleteProgress($log);

        return response()->json(['message' => 'Registro eliminado.', 'data' => $this->service->pileDetail($pile->fresh())]);
    }

    // ---------------------------------------------------------------- Catálogo de materiales

    public function materials(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->materials($request->boolean('active'))]);
    }

    public function storeMaterial(Request $request): JsonResponse
    {
        $material = $this->service->saveMaterial($request->validate($this->materialRules(true)));

        return response()->json(['message' => "Material «{$material->name}» creado.", 'data' => $material], 201);
    }

    public function updateMaterial(Request $request, PileMaterial $material): JsonResponse
    {
        $material = $this->service->saveMaterial($request->validate($this->materialRules(false)), $material);

        return response()->json(['message' => 'Material actualizado.', 'data' => $material]);
    }

    public function destroyMaterial(PileMaterial $material): JsonResponse
    {
        return response()->json(['message' => $this->service->deleteMaterial($material)]);
    }

    private function materialRules(bool $creating): array
    {
        return [
            'name' => ($creating ? 'required' : 'sometimes') . '|string|max:100',
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'pattern' => ['sometimes', 'nullable', Rule::in(PileMaterial::PATTERNS)],
            'description' => 'sometimes|nullable|string|max:255',
            'is_active' => 'sometimes|boolean',
            'sort' => 'sometimes|integer|min:0|max:10000',
        ];
    }

    // ---------------------------------------------------------------- Acero

    public function storeSteel(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'notes' => 'nullable|string|max:2000',
        ]);
        $this->service->registerSteel($pile, $data);

        return response()->json(['message' => 'Acero instalado registrado.', 'data' => $this->service->pileDetail($pile->fresh())], 201);
    }

    public function destroySteel(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $this->service->deleteSteel($pile);

        return response()->json(['message' => 'Registro de acero eliminado.', 'data' => $this->service->pileDetail($pile->fresh())]);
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

    /** Reglas de los datos de una pila; en la edición todos son opcionales. */
    private function pileRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'code' => "{$req}|string|max:20",
            'number' => 'sometimes|nullable|string|max:20',
            'name' => 'sometimes|nullable|string|max:255',
            'axis_x' => 'sometimes|nullable|string|max:20',
            'axis_y' => 'sometimes|nullable|string|max:20',
            'x' => "{$req}|numeric|min:-50|max:500",
            'y' => "{$req}|numeric|min:-50|max:500",
            'type' => 'sometimes|nullable|string|max:20',
            'shaft_d' => "{$req}|numeric|min:0.1|max:10",
            'bell_d' => 'sometimes|nullable|numeric|min:0.1|max:10',
            'casing_d' => 'sometimes|nullable|numeric|min:0.1|max:10',
            'target_depth' => 'sometimes|numeric|min:0.5|max:100',
            'bell_start_depth' => 'sometimes|numeric|min:0|max:100',
        ];
    }

    public function storePile(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $data = $request->validate($this->pileRules(true));
        $data['code'] = strtoupper(trim($data['code']));
        if (isset($data['number'])) {
            $data['number'] = strtoupper(trim($data['number'])) ?: null;
        }

        $pile = $this->service->createPile($tower, $data);

        return response()->json(['message' => "Pila {$pile->code} creada.", 'data' => $this->service->pileDetail($pile->fresh())], 201);
    }

    public function updatePile(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $data = $request->validate($this->pileRules(false));
        if (isset($data['code'])) {
            $data['code'] = strtoupper(trim($data['code']));
        }
        if (array_key_exists('number', $data)) {
            $data['number'] = strtoupper(trim((string) $data['number'])) ?: null;
        }

        $this->service->updatePile($pile, $data);

        return response()->json(['message' => 'Pila actualizada.', 'data' => $this->service->pileDetail($pile->fresh())]);
    }

    public function destroyPile(Request $request, Pile $pile): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $pile->tower);
        $this->service->deletePile($pile);

        return response()->json(['message' => "Pila {$pile->code} eliminada."]);
    }

    public function updateAxes(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $data = $request->validate([
            'axes_x' => 'present|array|max:60',
            'axes_x.*.name' => 'required|string|max:10',
            'axes_x.*.pos' => 'required|numeric|min:-50|max:500',
            'axes_y' => 'present|array|max:60',
            'axes_y.*.name' => 'required|string|max:10',
            'axes_y.*.pos' => 'required|numeric|min:-50|max:500',
        ]);

        $layout = $this->service->updateAxes($tower, $data['axes_x'], $data['axes_y']);

        return response()->json(['message' => 'Ejes guardados.', 'data' => $layout->only(['axes_x', 'axes_y'])]);
    }

    public function copyGeometry(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $data = $request->validate(['source_tower_id' => 'required|integer|exists:towers,id']);
        $source = Tower::findOrFail($data['source_tower_id']);
        $this->service->assertTowerAccess($request->user(), $source);

        $count = $this->service->copyGeometry($tower, $source);

        return response()->json(['message' => "Se copiaron {$count} pilas de {$source->name} a {$tower->name}."], 201);
    }

    public function clearGeometry(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);
        $this->service->clearGeometry($tower);

        return response()->json(['message' => "Se borró la geometría de {$tower->name}."]);
    }

    public function version(Request $request, Tower $tower): JsonResponse
    {
        $this->service->assertTowerAccess($request->user(), $tower);

        return response()->json(['data' => ['version' => $this->service->towerVersion($tower)]]);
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
