<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fondo (textura) de cada material para dibujarlo en el perfil de excavación:
 * solid | lines | dots | sand | diagonal | cross. Se elige en el catálogo junto con el color.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pile_materials', function (Blueprint $table) {
            $table->string('pattern', 20)->nullable()->after('color');
        });

        // Fondos sugeridos para los materiales iniciales (se pueden cambiar en el catálogo)
        foreach (['Relleno' => 'cross', 'Arcilla' => 'lines', 'Limo' => 'lines', 'Arena' => 'sand', 'Gravas / bolos' => 'dots', 'Roca' => 'diagonal'] as $name => $pattern) {
            DB::table('pile_materials')->where('name', $name)->whereNull('pattern')->update(['pattern' => $pattern]);
        }
    }

    public function down(): void
    {
        Schema::table('pile_materials', function (Blueprint $table) {
            $table->dropColumn('pattern');
        });
    }
};
