<?php

namespace App\Http\Modules\Pilas\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Pilas\Models\Pile;
use App\Http\Modules\Pilas\Models\PilePour;
use App\Http\Modules\Pilas\Models\PileProgressLog;
use App\Services\ExcelTable;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Exportación del seguimiento de pilas de una torre: tabla maestra, avances diarios y vaciados.
 */
class PileExportService
{
    protected const COLUMNS = [
        ['PILA', 9], ['CÓDIGO', 10], ['TIPO', 9], ['EJE X', 8], ['EJE Y', 8], ['ESTADO', 17],
        ['PROFUNDIDAD (M)', 14], ['COTA DE DISEÑO (M)', 14], ['FALTANTE (M)', 12], ['AVANCE (%)', 11],
        ['INICIO', 12], ['ÚLTIMO REGISTRO', 13], ['JORNADAS', 11], ['RENDIMIENTO (M/DÍA)', 15], ['FIN ESTIMADO', 13],
        ['ACERO INSTALADO', 13], ['VACIADO', 12], ['VOLUMEN TEÓRICO (M³)', 14],
    ];

    public function __construct(private PileService $service)
    {
    }

    /** @return list<array<int, mixed>> */
    public function rows(Tower $tower): array
    {
        return collect($this->service->towerDashboard($tower)['piles'])
            ->sortBy(fn (array $p) => $p['number'] ?? "~{$p['code']}", SORT_NATURAL)
            ->map(fn (array $p) => [
                $p['number'], $p['code'], $p['type'], $p['axis_x'], $p['axis_y'], $p['status_label'],
                $p['current_depth'], $p['target_depth'], $p['remaining_depth'], $p['progress_pct'],
                $p['started_at'], $p['last_date'], $p['working_days'], $p['avg_m_per_day'], $p['eta_date'],
                $p['steel_installed_at'], $p['poured_at'], round((float) $p['theoretical_volume'], 2),
            ])->values()->all();
    }

    public function spreadsheet(Tower $tower): Spreadsheet
    {
        $book = new Spreadsheet();
        $book->getProperties()->setCreator('Elite · Inverconstrucción')->setTitle("Seguimiento de pilas - {$tower->name}");
        $piles = Pile::where('tower_id', $tower->id)->get()->keyBy('id');

        $sheet = $book->getActiveSheet()->setTitle('Seguimiento');
        ExcelTable::write($sheet, "Seguimiento de pilas · {$tower->name}", self::COLUMNS, $this->rows($tower));

        $sheet = $book->createSheet()->setTitle('Avances diarios');
        ExcelTable::write($sheet, "Avances diarios · {$tower->name}", [
            ['PILA', 14], ['FECHA', 12], ['COTA INICIAL (M)', 12], ['COTA FINAL (M)', 12], ['AVANCE (M)', 11], ['MATERIAL', 20],
            ['DESEMBOMBE DE PIEDRA', 14], ['PULGADAS DE MINERÍA', 14], ['MOCHOS', 9], ['OBSERVACIONES', 50], ['REGISTRÓ', 24],
        ], $this->logs($piles)->map(fn (PileProgressLog $l) => [
            $piles[$l->pile_id]->label(), $l->date->toDateString(), $l->depth_start, $l->depth_end, $l->advance, $l->material?->name,
            $l->stone_removal, $l->mining_inches, $l->mochos ? 'Sí' : 'No', $l->notes, $l->user?->name,
        ]));

        $sheet = $book->createSheet()->setTitle('Vaciados');
        ExcelTable::write($sheet, "Vaciados · {$tower->name}", [
            ['PILA', 14], ['FECHA', 12], ['VOLUMEN TEÓRICO (M³)', 14], ['VOLUMEN REAL (M³)', 14], ["F'C", 12], ['ASENTAMIENTO', 14],
            ['REMISIÓN', 16], ['PROVEEDOR', 22], ['OBSERVACIONES', 50], ['REGISTRÓ', 24],
        ], PilePour::whereIn('pile_id', $piles->keys())->with('user:id,name')->orderBy('date')->get()->map(fn (PilePour $p) => [
            $piles[$p->pile_id]->label(), $p->date->toDateString(), (float) $p->theoretical_volume, (float) $p->actual_volume,
            $p->fc, $p->slump, $p->remision, $p->supplier, $p->notes, $p->user?->name,
        ]));

        $book->setActiveSheetIndex(0);

        return $book;
    }

    /** CSV de la tabla maestra, separado por punto y coma y con BOM para que Excel en español lo abra bien. */
    public function csv(Tower $tower): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_column(self::COLUMNS, 0), ';', '"', '');
        foreach ($this->rows($tower) as $row) {
            fputcsv($out, array_map(fn ($v) => is_float($v) ? str_replace('.', ',', (string) $v) : $v, $row), ';', '"', '');
        }
        rewind($out);

        return stream_get_contents($out);
    }

    private function logs(Collection $piles): Collection
    {
        return PileProgressLog::whereIn('pile_id', $piles->keys())
            ->with(['material:id,name', 'user:id,name'])
            ->orderBy('date')->orderBy('id')->get();
    }
}
