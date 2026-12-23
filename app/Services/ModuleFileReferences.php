<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dice qué registro de un módulo (anticipo, corte, cuenta de cobro, orden, factura...) usa un archivo del bucket.
 * Los módulos guardan sus archivos dentro de la carpeta del contrato (ej. 08 ANTICIPOS/ANT-0005/), así que se ven
 * también en Contratación y en el gestor documental: borrarlos desde ahí deja el registro sin su adjunto.
 */
class ModuleFileReferences
{
    /**
     * tabla => [etiqueta, columna con el código del registro (o null), columnas con rutas de archivo]
     */
    protected const SOURCES = [
        'anticipos' => ['el anticipo', 'code', ['file_path', 'support_file_path', 'multifox_file_path']],
        'anticipos_history' => ['el historial del anticipo', null, ['file_path']],
        'cortes' => ['el corte', 'code', ['file_path']],
        'cortes_history' => ['el historial del corte', null, ['file_path']],
        'cortes_invoices' => ['la factura del corte', 'invoice_number', ['file_path', 'multifox_file_path']],
        'cuentas_cobro' => ['la cuenta de cobro', 'code', ['file_path', 'multifox_file_path']],
        'cuentas_cobro_adjuntos' => ['un adjunto de cuenta de cobro', null, ['file_path']],
        'cuentas_cobro_documents' => ['un documento de cuenta de cobro', 'number', ['file_path']],
        'ordenes_documents' => ['un documento de orden', 'number', ['file_path']],
        'ordenes_adjuntos' => ['un adjunto de orden', null, ['file_path']],
        'facturacion_invoices' => ['la factura', 'invoice_number', ['file_path']],
        'facturacion_invoice_supports' => ['un soporte de factura', null, ['file_path']],
        'pagos_movimientos' => ['un movimiento de pago', 'reference', ['file_path']],
        'site_log_attachments' => ['la bitácora de obra', null, ['file_path']],
        'interventoria_reports' => ['un informe de interventoría', null, ['file_path']],
    ];

    /**
     * Descripción del primer registro que usa el archivo (ej. "el anticipo ANT-0005"), o null si ninguno.
     */
    public function find(string $path): ?string
    {
        $path = trim($path, '/');
        if ($path === '') {
            return null;
        }

        foreach (self::SOURCES as $table => [$label, $codeColumn, $columns]) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $columns = array_values(array_filter($columns, fn (string $column) => Schema::hasColumn($table, $column)));
            if ($columns === []) {
                continue;
            }

            $row = DB::table($table)
                ->where(function ($query) use ($columns, $path) {
                    foreach ($columns as $column) {
                        $query->orWhere($column, $path);
                    }
                })
                ->first();

            if ($row) {
                $code = $codeColumn && Schema::hasColumn($table, $codeColumn) ? ($row->{$codeColumn} ?? null) : null;

                return trim($label . ' ' . ($code ?? ''));
            }
        }

        return null;
    }

    /**
     * Lanza un error si el archivo lo usa algún módulo, para no dejar ese registro sin su adjunto.
     */
    public function assertNotInUse(string $path): void
    {
        $owner = $this->find($path);
        if ($owner !== null) {
            throw new \InvalidArgumentException("No se puede eliminar: el archivo es un adjunto de {$owner}. Si sobra, elimínalo o reemplázalo desde ese módulo.");
        }
    }
}
