<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - number: nombre con el que se conoce la pila en obra (P1…P74), además del código por ejes.
 * - steel_installed_at / steel_notes: instalación del acero, paso entre la excavación terminada y el vaciado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('piles', function (Blueprint $table) {
            $table->string('number', 20)->nullable()->after('code');
            $table->date('steel_installed_at')->nullable()->after('started_at');
            $table->text('steel_notes')->nullable()->after('steel_installed_at');
            $table->unique(['tower_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::table('piles', function (Blueprint $table) {
            $table->dropUnique(['tower_id', 'number']);
            $table->dropColumn(['number', 'steel_installed_at', 'steel_notes']);
        });
    }
};
