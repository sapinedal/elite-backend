<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los reembolsos siempre son indirectos: no se asocian a obra (corte, orden ni entrada) sino que esperan la aprobación
 * del analista contable, que registra el valor y los pasa a cuentas por pagar (frente Indirectos).
 *
 * Los reembolsos que estaban pendientes de obra pasan a Pendiente aprobación contable. Los que obra ya procesó no
 * cambian (su corte u orden ya los registró).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('facturacion_invoices')
            ->where('document_type', 'reembolso')
            ->where('status', 'pendiente')
            ->whereNull('deleted_at')
            ->update(['status' => 'pendiente_contable', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('facturacion_invoices')
            ->where('document_type', 'reembolso')
            ->where('status', 'pendiente_contable')
            ->whereNull('deleted_at')
            ->update(['status' => 'pendiente', 'updated_at' => now()]);
    }
};
