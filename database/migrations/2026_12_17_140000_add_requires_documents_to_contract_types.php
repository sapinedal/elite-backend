<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Por tipo de contrato se decide si Contratación exige los adjuntos (documentación legal, pliego, contrato,
 * acta de inicio). Las Órdenes de Servicio no los exigen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_types', function (Blueprint $table) {
            $table->boolean('requires_documents')->default(true)->after('description');
        });

        DB::table('contract_types')
            ->whereRaw('lower(name) in (?, ?)', ['órdenes de servicio', 'ordenes de servicio'])
            ->update(['requires_documents' => false]);
    }

    public function down(): void
    {
        Schema::table('contract_types', function (Blueprint $table) {
            $table->dropColumn('requires_documents');
        });
    }
};
