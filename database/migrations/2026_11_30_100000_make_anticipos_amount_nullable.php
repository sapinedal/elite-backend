<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El anticipo radicado desde una factura del mes no lleva valor: lo indica Contabilidad al aprobarlo,
 * igual que en los cortes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('anticipos', function (Blueprint $table) {
            $table->decimal('amount', 15, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('anticipos', function (Blueprint $table) {
            $table->decimal('amount', 15, 2)->nullable(false)->change();
        });
    }
};
