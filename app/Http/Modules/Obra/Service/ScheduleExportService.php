<?php

namespace App\Http\Modules\Obra\Service;

use App\Http\Modules\Configuracion\Models\Tower;
use App\Http\Modules\Obra\Models\ScheduleActivity;
use App\Services\ExcelTable;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Exportación de la programación de obra: Excel (tabla y diagrama) y datos del diagrama para el PDF.
 */
class ScheduleExportService
{
    /** Con más semanas que estas, el diagrama de Excel pasa a columnas por mes. */
    protected const MAX_WEEKS = 80;

    public function __construct(private ScheduleService $service)
    {
    }

    public function spreadsheet(Tower $tower): Spreadsheet
    {
        $activities = collect($this->service->dashboard($tower)['activities']);
        $names = $activities->pluck('name', 'id');

        $book = new Spreadsheet();
        $book->getProperties()->setCreator('Elite · Inverconstrucción')->setTitle("Programación de obra - {$tower->name}");

        $sheet = $book->getActiveSheet()->setTitle('Programación');
        ExcelTable::write($sheet, "Programación de obra · {$tower->name}", [
            ['CAPÍTULO', 22], ['ACTIVIDAD', 44], ['TIPO', 11], ['INICIO', 12], ['FIN', 12], ['DURACIÓN (DÍAS)', 11], ['RESPONSABLE', 26],
            ['PROGRAMADO (%)', 14], ['EJECUTADO (%)', 13], ['DIFERENCIA', 12], ['ESTADO', 14], ['PREDECESORAS', 40], ['TAREAS', 9], ['NOTAS', 40],
        ], $activities->map(fn (array $a) => [
            $a['chapter'], $a['name'], $a['type'] === ScheduleActivity::TYPE_MILESTONE ? 'Hito' : 'Actividad', $a['start_date'], $a['end_date'],
            $a['duration'], $a['responsible']['name'] ?? null, $a['planned'], $a['progress'], round($a['progress'] - $a['planned'], 1),
            $a['status_label'], collect($a['predecessor_ids'])->map(fn ($id) => $names[$id] ?? null)->filter()->implode(', '), count($a['tasks']), $a['notes'],
        ]), 'La programación no tiene actividades.');

        if ($activities->isNotEmpty()) {
            $this->writeGantt($book, $tower, $activities);
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    protected function writeGantt(Spreadsheet $book, Tower $tower, $activities): void
    {
        $from = Carbon::parse($activities->min('start_date'));
        $to = Carbon::parse($activities->max('end_date'));
        $weekly = $from->diffInWeeks($to) <= self::MAX_WEEKS;

        $periods = [];
        for ($d = $weekly ? $from->copy()->startOfWeek() : $from->copy()->startOfMonth(); $d->lte($to); $weekly ? $d->addWeek() : $d->addMonth()) {
            $end = $weekly ? $d->copy()->addDays(6) : $d->copy()->endOfMonth();
            $periods[] = [$d->toDateString(), $end->toDateString(), $weekly ? $d->format('d/m/y') : $d->format('m/Y')];
        }

        $sheet = $book->createSheet()->setTitle('Gantt');
        ExcelTable::write($sheet, "Diagrama de Gantt · {$tower->name}", [
            ['ACTIVIDAD', 44], ['EJECUTADO (%)', 12], ...array_map(fn ($p) => [$p[2], $weekly ? 5 : 8], $periods),
        ], $activities->map(fn (array $a) => [$a['name'], $a['progress']]));
        $sheet->setAutoFilter('');
        $sheet->freezePane('C4');
        $sheet->getStyle('C3:' . Coordinate::stringFromColumnIndex(count($periods) + 2) . '3')->getAlignment()->setTextRotation(90);
        $sheet->getRowDimension(3)->setRowHeight(56);

        foreach ($activities->values() as $i => $a) {
            // La parte ejecutada va en color lleno y lo que falta en claro
            $doneUntil = Carbon::parse($a['start_date'])->addDays((int) round($a['duration'] * $a['progress'] / 100) - 1)->toDateString();
            foreach ($periods as $j => [$start, $end]) {
                if ($a['start_date'] > $end || $a['end_date'] < $start) {
                    continue;
                }
                $color = match (true) {
                    $a['type'] === ScheduleActivity::TYPE_MILESTONE => ExcelTable::ORANGE,
                    $a['progress'] > 0 && $doneUntil >= max($start, $a['start_date']) => ExcelTable::NAVY,
                    default => '9CC3D5',
                };
                $sheet->getStyle([$j + 3, $i + 4])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
            }
        }
    }

    /** Posición de cada barra en porcentaje del rango total, para dibujarlas en el PDF. */
    public function pdfData(Tower $tower): array
    {
        $data = $this->service->dashboard($tower);
        $activities = collect($data['activities']);
        $months = [];
        $todayPct = null;

        if ($activities->isNotEmpty()) {
            $from = Carbon::parse($activities->min('start_date'))->startOfMonth();
            $to = Carbon::parse($activities->max('end_date'))->endOfMonth()->startOfDay();
            $total = (int) $from->diffInDays($to) + 1;
            $pct = fn (string $date) => round($from->diffInDays(Carbon::parse($date)) / $total * 100, 2);

            for ($d = $from->copy(); $d->lte($to); $d->addMonth()) {
                $months[] = ['label' => $d->locale('es')->isoFormat('MMM YY'), 'left' => $pct($d->toDateString()), 'width' => round($d->daysInMonth / $total * 100, 2)];
            }
            $activities = $activities->map(fn (array $a) => [...$a, 'left' => $pct($a['start_date']), 'width' => max(0.6, round($a['duration'] / $total * 100, 2))]);
            if ($data['today'] >= $from->toDateString() && $data['today'] <= $to->toDateString()) {
                $todayPct = $pct($data['today']);
            }
        }

        return [...$data, 'groups' => $activities->groupBy(fn (array $a) => $a['chapter'] ?: 'Sin capítulo'), 'months' => $months, 'todayPct' => $todayPct];
    }
}
