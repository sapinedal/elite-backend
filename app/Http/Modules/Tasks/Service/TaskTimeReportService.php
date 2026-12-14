<?php

namespace App\Http\Modules\Tasks\Service;

use App\Http\Modules\Configuracion\Models\Area;
use App\Http\Modules\Tasks\Models\Task;
use App\Http\Modules\Users\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reporte de tiempos de la bitácora por área.
 *
 * Los tiempos salen del historial de cambios de estado (task_audit_logs): cada vez que una tarea
 * cambia de estado queda la hora exacta, así que se puede medir cuántas horas pasó en
 * "Por hacer", "En progreso" y "En espera", y cuánto tardó desde que se creó hasta que se completó.
 *
 * Acceso:
 * - bitacora.reporte_tiempos_todas: cualquier área.
 * - bitacora.reporte_tiempos: solo el área del usuario.
 */
class TaskTimeReportService
{
    public const PERMISSION_OWN_AREA = 'bitacora.reporte_tiempos';
    public const PERMISSION_ALL_AREAS = 'bitacora.reporte_tiempos_todas';

    protected const TZ = 'America/Bogota';
    protected const NAVY = '004C6C';
    protected const ORANGE = 'EE9D4C';
    protected const STATUSES = ['Por hacer', 'En progreso', 'En espera'];

    /**
     * Áreas cuyo reporte puede descargar el usuario.
     */
    public function allowedAreas(User $user): Collection
    {
        if ($user->can(self::PERMISSION_ALL_AREAS)) {
            return Area::orderBy('name')->get(['id', 'name']);
        }

        if ($user->can(self::PERMISSION_OWN_AREA) && $user->area_id) {
            return Area::whereKey($user->area_id)->get(['id', 'name']);
        }

        return collect();
    }

    public function canDownload(User $user, int $areaId): bool
    {
        return $this->allowedAreas($user)->contains('id', $areaId);
    }

    /**
     * Tareas del área creadas o completadas dentro del periodo, con sus tiempos calculados.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(User $user, int $areaId, string $from, string $to, ?int $projectId = null): array
    {
        $start = Carbon::parse($from, self::TZ)->startOfDay();
        $end = Carbon::parse($to, self::TZ)->endOfDay();

        $tasks = Task::query()
            ->accessibleBy($user)
            ->where('area_id', $areaId)
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->where(function ($q) use ($start, $end, $from, $to) {
                $q->whereBetween('created_at', [$start->copy()->utc(), $end->copy()->utc()])
                  ->orWhereBetween('actual_end_date', [$from, $to]);
            })
            ->with([
                'project:id,name',
                'requestedBy:id,name',
                'responsible:id,name',
                'auditLogs' => fn ($q) => $q->reorder()->orderBy('created_at')->orderBy('id'),
            ])
            ->withCount('observations')
            ->orderBy('created_at')
            ->get();

        $now = Carbon::now();

        return $tasks->map(fn (Task $task) => $this->measure($task, $now))->all();
    }

    /**
     * Calcula los tiempos de una tarea recorriendo su historial de estados.
     */
    protected function measure(Task $task, CarbonInterface $now): array
    {
        $hours = array_fill_keys(self::STATUSES, 0.0);
        $current = null;
        $since = $task->created_at;
        $completedAt = null;
        $reopened = 0;

        foreach ($task->auditLogs as $log) {
            $change = $log->changes['status'] ?? null;
            if (!$change || !array_key_exists('new', $change)) {
                continue;
            }

            $new = $change['new'];

            if ($log->action === 'created') {
                $current = $new;
                $since = $log->created_at;
            } else {
                $current ??= $change['old'] ?? null;
                $this->accumulate($hours, $current, $since, $log->created_at);

                if ($current === 'Completada' && $new !== 'Completada') {
                    $reopened++;
                }

                $current = $new;
                $since = $log->created_at;
            }

            // Se toma la última vez que se completó (si la reabrieron, cuenta el cierre definitivo)
            $completedAt = $new === 'Completada' ? $log->created_at : null;
        }

        // Tareas sin historial (anteriores a la auditoría): se asume su estado actual desde la creación
        $current ??= $task->status;

        if ($current !== 'Completada') {
            $this->accumulate($hours, $current, $since, $now);
            $completedAt = null;
        } elseif (!$completedAt && $task->actual_end_date) {
            $completedAt = Carbon::parse($task->actual_end_date->toDateString(), self::TZ)->endOfDay();
        }

        $startDate = $task->start_date;
        $plannedDays = ($startDate && $task->scheduled_end_date)
            ? $startDate->diffInDays($task->scheduled_end_date) + 1
            : null;

        $realStart = $startDate ?? Carbon::parse($task->created_at)->timezone(self::TZ)->startOfDay();
        $realDays = $task->actual_end_date
            ? (int) $realStart->copy()->startOfDay()->diffInDays($task->actual_end_date->copy()->startOfDay()) + 1
            : null;

        $onTime = null;
        if ($task->scheduled_end_date) {
            $onTime = $task->actual_end_date
                ? $task->actual_end_date->lte($task->scheduled_end_date)
                : ($task->status === 'Completada' ? null : Carbon::today(self::TZ)->lte($task->scheduled_end_date));
        }

        $totalHours = $completedAt
            ? round(Carbon::parse($task->created_at)->diffInMinutes($completedAt) / 60, 2)
            : null;

        return [
            'id' => $task->id,
            'project' => $task->project?->name,
            'title' => $task->title,
            'responsible' => $task->responsible?->name ?? 'Sin responsable',
            'requested_by' => $task->requestedBy?->name,
            'priority' => $task->priority,
            'status' => $task->status,
            'created_at' => Carbon::parse($task->created_at)->timezone(self::TZ),
            'start_date' => $task->start_date,
            'scheduled_end_date' => $task->scheduled_end_date,
            'completed_at' => $completedAt ? Carbon::parse($completedAt)->timezone(self::TZ) : null,
            'planned_days' => $plannedDays,
            'real_days' => $realDays,
            'deviation_days' => ($plannedDays !== null && $realDays !== null) ? $realDays - $plannedDays : null,
            'on_time' => $onTime,
            'hours_todo' => round($hours['Por hacer'], 2),
            'hours_in_progress' => round($hours['En progreso'], 2),
            'hours_waiting' => round($hours['En espera'], 2),
            'hours_total' => $totalHours,
            'reopened' => $reopened,
            'observations' => (int) $task->observations_count,
        ];
    }

    protected function accumulate(array &$hours, ?string $status, $from, $to): void
    {
        if ($status && array_key_exists($status, $hours) && $from && $to) {
            $hours[$status] += max(0, Carbon::parse($from)->diffInMinutes(Carbon::parse($to))) / 60;
        }
    }

    /**
     * Resumen por responsable: cantidad de tareas y promedios de tiempo.
     *
     * @return list<array<string, mixed>>
     */
    public function summary(array $rows): array
    {
        $avg = fn (Collection $values) => $values->filter(fn ($v) => $v !== null)->isEmpty()
            ? null
            : round($values->filter(fn ($v) => $v !== null)->avg(), 2);

        return collect($rows)
            ->groupBy('responsible')
            ->map(function (Collection $items, string $name) use ($avg) {
                $completed = $items->where('status', 'Completada');
                $withDeadline = $completed->filter(fn ($r) => $r['on_time'] !== null);

                return [
                    'responsible' => $name,
                    'total' => $items->count(),
                    'completed' => $completed->count(),
                    'open' => $items->count() - $completed->count(),
                    'overdue' => $items->filter(fn ($r) => $r['status'] !== 'Completada' && $r['on_time'] === false)->count(),
                    'on_time_pct' => $withDeadline->isEmpty() ? null : round($withDeadline->where('on_time', true)->count() / $withDeadline->count(), 4),
                    'avg_hours_total' => $avg($completed->pluck('hours_total')),
                    'avg_hours_in_progress' => $avg($completed->pluck('hours_in_progress')),
                    'avg_hours_waiting' => $avg($completed->pluck('hours_waiting')),
                    'avg_real_days' => $avg($completed->pluck('real_days')),
                ];
            })
            ->sortBy('responsible')
            ->values()
            ->all();
    }

    public function build(string $areaName, string $from, string $to, array $rows): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()->setCreator('Elite · Inverconstrucción')->setTitle("Tiempos de tareas - {$areaName}");

        $period = Carbon::parse($from)->format('d/m/Y') . ' al ' . Carbon::parse($to)->format('d/m/Y');

        $summarySheet = $spreadsheet->getActiveSheet();
        $summarySheet->setTitle('Resumen por persona');
        $this->writeSummary($summarySheet, $areaName, $period, $this->summary($rows));

        $detailSheet = $spreadsheet->createSheet();
        $detailSheet->setTitle('Detalle de tareas');
        $this->writeDetail($detailSheet, $areaName, $period, $rows);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    protected function writeSummary(Worksheet $sheet, string $area, string $period, array $summary): void
    {
        $headers = ['RESPONSABLE', 'TAREAS', 'COMPLETADAS', 'ABIERTAS', 'VENCIDAS', '% A TIEMPO',
            'PROM. HORAS TOTAL (CREACIÓN → CIERRE)', 'PROM. HORAS EN PROGRESO', 'PROM. HORAS EN ESPERA', 'PROM. DÍAS REALES'];
        $widths = [34, 10, 14, 11, 11, 12, 22, 18, 18, 14];

        $this->title($sheet, "TIEMPOS DE TAREAS · {$area} · {$period}", 'J');
        $this->headerRow($sheet, 3, $headers, $widths);

        $row = 4;
        foreach ($summary as $s) {
            $sheet->fromArray([
                $s['responsible'], $s['total'], $s['completed'], $s['open'], $s['overdue'], $s['on_time_pct'],
                $s['avg_hours_total'], $s['avg_hours_in_progress'], $s['avg_hours_waiting'], $s['avg_real_days'],
            ], null, "A{$row}", true);
            $row++;
        }

        if (!$summary) {
            $sheet->setCellValue('A4', 'No hay tareas del área en el periodo seleccionado.');
            return;
        }

        $last = $row - 1;
        $sheet->getStyle("F4:F{$last}")->getNumberFormat()->setFormatCode('0%');
        $sheet->getStyle("G4:J{$last}")->getNumberFormat()->setFormatCode('#,##0.00');
        $this->body($sheet, "A4:J{$last}");

        $sheet->setCellValue("A{$row}", 'TOTAL');
        foreach (['B', 'C', 'D', 'E'] as $col) {
            $sheet->setCellValue("{$col}{$row}", "=SUM({$col}4:{$col}{$last})");
        }
        $sheet->getStyle("A{$row}:J{$row}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
        ]);

        $note = $row + 2;
        $sheet->setCellValue("A{$note}", 'Los promedios de horas y días se calculan sobre las tareas completadas. Las horas son calendario y salen del historial de cambios de estado.');
        $sheet->mergeCells("A{$note}:J{$note}");
        $sheet->getStyle("A{$note}")->getFont()->setItalic(true)->getColor()->setRGB('64748B');
        $sheet->freezePane('B4');
    }

    protected function writeDetail(Worksheet $sheet, string $area, string $period, array $rows): void
    {
        $headers = ['ID', 'PROYECTO', 'TAREA', 'RESPONSABLE', 'SOLICITADA POR', 'PRIORIDAD', 'ESTADO',
            'CREADA', 'FECHA INICIO', 'FIN PROGRAMADO', 'COMPLETADA', 'DÍAS PLANEADOS', 'DÍAS REALES',
            'DESVIACIÓN (DÍAS)', '¿A TIEMPO?', 'HORAS POR HACER', 'HORAS EN PROGRESO', 'HORAS EN ESPERA',
            'HORAS TOTAL (CREACIÓN → CIERRE)', 'REAPERTURAS', 'OBSERVACIONES'];
        $widths = [8, 20, 48, 28, 24, 10, 13, 17, 13, 14, 17, 11, 11, 12, 11, 12, 13, 12, 18, 12, 13];

        $this->title($sheet, "DETALLE DE TAREAS · {$area} · {$period}", 'U');
        $this->headerRow($sheet, 3, $headers, $widths);

        $date = fn ($d) => $d ? $d->format('d/m/Y') : null;
        $dateTime = fn ($d) => $d ? $d->format('d/m/Y H:i') : null;
        $yesNo = fn ($v) => $v === null ? '' : ($v ? 'Sí' : 'No');

        $row = 4;
        foreach ($rows as $r) {
            $sheet->fromArray([
                $r['id'], $r['project'], $r['title'], $r['responsible'], $r['requested_by'], $r['priority'], $r['status'],
                $dateTime($r['created_at']), $date($r['start_date']), $date($r['scheduled_end_date']), $dateTime($r['completed_at']),
                $r['planned_days'], $r['real_days'], $r['deviation_days'], $yesNo($r['on_time']),
                $r['hours_todo'], $r['hours_in_progress'], $r['hours_waiting'], $r['hours_total'],
                $r['reopened'], $r['observations'],
            ], null, "A{$row}", true);
            $row++;
        }

        if (!$rows) {
            $sheet->setCellValue('A4', 'No hay tareas del área en el periodo seleccionado.');
            return;
        }

        $last = $row - 1;
        $sheet->getStyle("P4:S{$last}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("C4:C{$last}")->getAlignment()->setWrapText(true);
        $this->body($sheet, "A4:U{$last}");
        $sheet->setAutoFilter("A3:U{$last}");
        $sheet->freezePane('D4');
    }

    protected function title(Worksheet $sheet, string $text, string $lastCol): void
    {
        $sheet->setCellValue('A1', mb_strtoupper($text));
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NAVY]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);
    }

    protected function headerRow(Worksheet $sheet, int $row, array $headers, array $widths): void
    {
        foreach ($widths as $i => $width) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($width);
        }

        $sheet->fromArray($headers, null, "A{$row}");
        $lastCol = $sheet->getHighestColumn($row);
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ORANGE]],
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(32);
    }

    protected function body(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'CBD5E1']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP],
        ]);
    }
}
