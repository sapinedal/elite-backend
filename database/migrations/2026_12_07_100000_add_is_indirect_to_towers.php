<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Frentes indirectos (ej. INDIRECTOS en Ciudadela San Miguel): las cuentas de cobro radicadas en ellos siguen el flujo
 * de General / Indirectos (Director de Obra -> Gerencia -> Contabilidad), sin cargue ni liquidación ERP.
 *
 * Las cuentas de esos frentes que estaban esperando el cargue ERP (y aún no tienen documentos) pasan a la aprobación
 * de Contabilidad: ya tienen las aprobaciones de Director de Obra y Gerencia. Las que ya están en el cuadro de pagos
 * no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('towers', 'is_indirect')) {
            Schema::table('towers', function (Blueprint $table) {
                $table->boolean('is_indirect')->default(false)->after('code');
            });
        }

        DB::table('towers')
            ->where(fn ($q) => $q->whereRaw("upper(trim(coalesce(code, ''))) = 'IND'")->orWhereRaw("upper(trim(name)) like 'INDIRECTO%'"))
            ->update(['is_indirect' => true, 'updated_at' => now()]);

        $towerIds = DB::table('towers')->where('is_indirect', true)->pluck('id');
        if ($towerIds->isEmpty()) {
            return;
        }

        $cuentas = DB::table('cuentas_cobro')
            ->whereIn('tower_id', $towerIds)
            ->whereNull('deleted_at')
            ->where('status', 'pendiente_erp')
            ->whereNotExists(fn ($q) => $q->from('cuentas_cobro_documents')->whereColumn('cuentas_cobro_documents.cuenta_cobro_id', 'cuentas_cobro.id'))
            ->pluck('id');

        foreach ($cuentas as $id) {
            DB::table('cuentas_cobro')->where('id', $id)->update([
                'status' => 'pendiente_aprobacion_contable',
                'current_step' => null,
                'updated_at' => now(),
            ]);
            DB::table('cuentas_cobro_history')->insert([
                'cuenta_cobro_id' => $id,
                'stage' => 'aprobacion_contable',
                'action' => 'flujo_indirecto',
                'comment' => 'Frente indirecto: no requiere cargue ni liquidación ERP. Pasa a la aprobación de Contabilidad.',
                'user_id' => null,
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('cuentas_cobro_history')->where('action', 'flujo_indirecto')->pluck('cuenta_cobro_id');
        DB::table('cuentas_cobro')->whereIn('id', $ids)->where('status', 'pendiente_aprobacion_contable')
            ->update(['status' => 'pendiente_erp', 'current_step' => 'erp', 'updated_at' => now()]);
        DB::table('cuentas_cobro_history')->where('action', 'flujo_indirecto')->delete();

        if (Schema::hasColumn('towers', 'is_indirect')) {
            Schema::table('towers', function (Blueprint $table) {
                $table->dropColumn('is_indirect');
            });
        }
    }
};
