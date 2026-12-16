<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de materiales (elementos del suelo) que se encuentran al excavar las pilas. Es uno solo para
 * todas las torres: el suelo tiene la misma composición, así que se elige de la misma lista en cada registro.
 *
 * Cada jornada de excavación guarda además el material encontrado, el desembombe de piedra, las pulgadas
 * de minería y si hubo excavación de mochos (con su soporte).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pile_materials', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('color', 20)->nullable();
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('pile_materials')->insert(collect([
            ['Relleno', '#a8a29e'],
            ['Arcilla', '#b45309'],
            ['Limo', '#ca8a04'],
            ['Arena', '#facc15'],
            ['Gravas / bolos', '#78716c'],
            ['Roca', '#475569'],
        ])->map(fn ($m, $i) => ['name' => $m[0], 'color' => $m[1], 'is_active' => true, 'sort' => $i, 'created_at' => $now, 'updated_at' => $now])->all());

        Schema::table('pile_progress_logs', function (Blueprint $table) {
            $table->foreignId('material_id')->nullable()->after('advance')->constrained('pile_materials')->nullOnDelete();
            $table->decimal('stone_removal', 8, 2)->nullable()->after('material_id'); // desembombe de piedra
            $table->decimal('mining_inches', 8, 2)->nullable()->after('stone_removal'); // pulgadas de minería
            $table->boolean('mochos')->default(false)->after('mining_inches'); // hubo excavación de mochos
            $table->string('support_path')->nullable()->after('mochos');
            $table->string('support_name')->nullable()->after('support_path');
        });
    }

    public function down(): void
    {
        Schema::table('pile_progress_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('material_id');
            $table->dropColumn(['stone_removal', 'mining_inches', 'mochos', 'support_path', 'support_name']);
        });
        Schema::dropIfExists('pile_materials');
    }
};
