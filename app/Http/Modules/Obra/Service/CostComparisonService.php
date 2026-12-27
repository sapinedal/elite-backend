<?php

namespace App\Http\Modules\Obra\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Documental\Models\ProjectDocumentLink;
use App\Http\Modules\Documental\Service\DocumentalService;
use App\Http\Modules\Obra\Models\CostComparison;
use App\Http\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Comparativo de gerencia: cada mes se lee la hoja «COMPARATIVO GERENCIA» del Excel del presupuesto y se guarda como
 * un corte, para ver el último y compararlo con el anterior aunque el archivo cambie.
 */
class CostComparisonService
{
    public const SHEET = 'COMPARATIVO GERENCIA';

    /** Columnas de la tabla de rubros => palabra que debe traer su encabezado */
    private const COLUMNS = [
        'ideal' => ['C', 'ideal'],
        'labor' => ['D', 'mano de obra'],
        'supplies' => ['E', 'insumos'],
        'all_in' => ['F', 'todo costo'],
        'total' => ['G', 'total'],
        'share' => ['K', '% del directo'],
        'difference' => ['L', 'diferencia'],
        'difference_value' => ['M', 'diferencia'],
        'status' => ['N', 'estado'],
        'reference' => ['O', 'torre'],
    ];

    public function __construct(private DocumentalService $documental)
    {
    }

    public function show(Tower $tower, ?string $period): array
    {
        $cuts = CostComparison::where('tower_id', $tower->id)->orderByDesc('period')->with('user:id,name')->get();
        $index = $period ? $cuts->search(fn (CostComparison $c) => $c->period->format('Y-m') === $period) : 0;
        $cut = $index === false ? null : $cuts->get($index);
        $previous = $cut ? $cuts->get($index + 1) : null;
        $before = collect($previous->data['rows'] ?? [])->keyBy('name');

        return [
            'periods' => $cuts->map(fn (CostComparison $c) => $c->period->format('Y-m'))->values(),
            'default_source' => ProjectDocumentLink::where('project_id', $tower->project_id)->where('tower_id', $tower->id)
                ->where('module', 'presupuesto')->where('kind', 'file')->orderBy('sort_order')->value('target'),
            'cut' => $cut ? [
                'id' => $cut->id,
                'period' => $cut->period->format('Y-m'),
                'source' => basename($cut->source_path),
                'loaded_by' => $cut->user?->name,
                'loaded_at' => $cut->updated_at->toIso8601String(),
                'total' => $cut->data['total'],
                'previous' => $previous ? ['period' => $previous->period->format('Y-m'), 'total' => $previous->data['total']['total']] : null,
                'rows' => array_map(fn (array $row) => $row + [
                    'change' => $before->has($row['name']) ? $row['total'] - $before[$row['name']]['total'] : null,
                ], $cut->data['rows']),
            ] : null,
        ];
    }

    public function load(Tower $tower, string $period, string $rawPath, User $user): CostComparison
    {
        $path = $this->documental->setActiveProject($tower->project_id)->normalizePath($rawPath);
        $disk = $this->documental->getDisk();
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['xlsx', 'xlsm'], true)
            || !$this->documental->getUserPermissionsForPath($user, $path)['can_read'] || !$disk->exists($path)) {
            throw ValidationException::withMessages(['path' => 'Elige un archivo de Excel (.xlsx o .xlsm) del repositorio.']);
        }

        $temporary = tempnam(sys_get_temp_dir(), 'comparativo');
        try {
            file_put_contents($temporary, $disk->readStream($path));
            $data = $this->parse($temporary);
        } finally {
            @unlink($temporary);
        }

        return CostComparison::updateOrCreate(
            ['tower_id' => $tower->id, 'period' => Carbon::createFromFormat('!Y-m', $period)->startOfMonth()],
            ['source_path' => $path, 'data' => $data, 'created_by' => $user->id],
        );
    }

    /** @return array{rows: array, total: array} */
    public function parse(string $file): array
    {
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly([self::SHEET]);
            $sheet = $reader->load($file)->getSheetByName(self::SHEET);
        } catch (Throwable $e) {
            report($e);
            $sheet = null;
        }
        if (!$sheet) {
            $this->invalid('El archivo no tiene la hoja «' . self::SHEET . '».');
        }

        $header = null;
        for ($row = 1; $row <= 40 && !$header; $row++) {
            $header = mb_strtolower(trim((string) $sheet->getCell("A{$row}")->getValue())) === 'rubro' ? $row : null;
        }
        foreach (self::COLUMNS as [$column, $word]) {
            if (!$header || !str_contains(mb_strtolower((string) $sheet->getCell("{$column}{$header}")->getValue()), $word)) {
                $this->invalid('La hoja «' . self::SHEET . '» cambió de estructura: no se encontraron las columnas esperadas.');
            }
        }

        $rows = [];
        for ($row = $header + 1; $row <= $header + 60; $row++) {
            $name = trim((string) $sheet->getCell("A{$row}")->getValue());
            if ($name === '') {
                break;
            }
            $values = $this->row($sheet, $row, $name);
            if (str_starts_with(mb_strtoupper($name), 'TOTAL')) {
                if ($values['total'] <= 0) {
                    break;
                }

                return ['rows' => $rows, 'total' => $values];
            }
            $rows[] = $values;
        }
        $this->invalid('No se encontró el total de costos directos. Abre el archivo en Excel, guárdalo de nuevo y vuelve a cargarlo.');
    }

    private function row(Worksheet $sheet, int $row, string $name): array
    {
        $values = ['name' => $name];
        foreach (self::COLUMNS as $key => [$column]) {
            $value = $this->value($sheet->getCell("{$column}{$row}"));
            $values[$key] = $key === 'status' ? trim((string) $value) : (is_numeric($value) ? (float) $value : 0.0);
        }

        return $values;
    }

    /** Resultado que Excel dejó guardado: las fórmulas dependen de otras hojas que no se cargan. */
    private function value(Cell $cell): mixed
    {
        return $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['path' => $message]);
    }
}
