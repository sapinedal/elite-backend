<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Escribe una tabla con el estilo de los reportes de ELITE: título en la fila 1, encabezados en la 3 y datos desde la 4.
 */
class ExcelTable
{
    public const NAVY = '004C6C';
    public const ORANGE = 'EE9D4C';

    /**
     * @param array<int, array{0: string, 1: int}> $columns [encabezado, ancho]
     * @param iterable<array<int, mixed>> $rows
     * @return int última fila escrita
     */
    public static function write(Worksheet $sheet, string $title, array $columns, iterable $rows, string $empty = 'No hay registros.'): int
    {
        $lastCol = Coordinate::stringFromColumnIndex(count($columns));

        $sheet->setCellValueExplicit('A1', mb_strtoupper($title), DataType::TYPE_STRING);
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NAVY]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        foreach ($columns as $i => [$header, $width]) {
            $sheet->setCellValue([$i + 1, 3], $header);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($width);
        }
        $sheet->getStyle("A3:{$lastCol}3")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ORANGE]],
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(32);

        $row = 4;
        foreach ($rows as $values) {
            foreach (array_values($values) as $i => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                // El texto se escribe como texto: una nota que empiece por «=» no se debe ejecutar como fórmula
                is_string($value)
                    ? $sheet->setCellValueExplicit([$i + 1, $row], $value, DataType::TYPE_STRING)
                    : $sheet->setCellValue([$i + 1, $row], $value);
            }
            $row++;
        }

        if ($row === 4) {
            $sheet->setCellValue('A4', $empty);

            return 4;
        }

        $last = $row - 1;
        $sheet->getStyle("A4:{$lastCol}{$last}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'CBD5E1']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP],
        ]);
        $sheet->setAutoFilter("A3:{$lastCol}{$last}");
        $sheet->freezePane('B4');

        return $last;
    }
}
