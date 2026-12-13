<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seguimiento de pilas (caissons) por torre. La torre funciona como centro de costos:
 * cada una tiene su planta (ejes), su perfil geotécnico y sus pilas, con el avance diario
 * de excavación y el registro de vaciado.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Planta de cimentación de la torre: ejes y valores por defecto de las pilas nuevas
        Schema::create('pile_layouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->unique()->constrained('towers')->cascadeOnDelete();
            $table->json('axes_x')->nullable(); // [{name, pos, dim}]
            $table->json('axes_y')->nullable();
            $table->decimal('default_target_depth', 6, 2)->default(19.50);
            $table->decimal('default_bell_start_depth', 6, 2)->default(18.00);
            $table->string('template')->nullable(); // plantilla de la que se cargó la geometría
            $table->timestamps();
        });

        // Perfil geotécnico de la torre
        Schema::create('pile_strata', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->constrained('towers')->cascadeOnDelete();
            $table->string('name');
            $table->decimal('depth_start', 6, 2);
            $table->decimal('depth_end', 6, 2);
            $table->string('color', 20)->nullable();
            $table->string('pattern', 20)->nullable(); // clay | gravel | rock | sand
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('piles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->constrained('towers')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name')->nullable();
            $table->string('axis_x', 20)->nullable();
            $table->string('axis_y', 20)->nullable();
            $table->string('type', 20)->nullable(); // CT1, CT2…
            $table->decimal('shaft_d', 5, 2)->default(1.00);
            $table->decimal('bell_d', 5, 2)->nullable();
            $table->decimal('casing_d', 5, 2)->nullable();
            $table->decimal('x', 8, 3)->default(0);
            $table->decimal('y', 8, 3)->default(0);
            $table->decimal('target_depth', 6, 2)->default(19.50);
            $table->decimal('bell_start_depth', 6, 2)->default(18.00);
            // Estado calculado a partir de los registros (se guarda para filtrar y para el tablero)
            $table->decimal('current_depth', 6, 2)->default(0);
            $table->string('status', 20)->default('pending'); // pending | digging | campana | done | poured
            $table->date('started_at')->nullable();
            $table->timestamps();

            $table->unique(['tower_id', 'code']);
            $table->index(['tower_id', 'status']);
        });

        // Avance diario de excavación (cota alcanzada al final de la jornada)
        Schema::create('pile_progress_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pile_id')->constrained('piles')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('depth_start', 6, 2)->default(0);
            $table->decimal('depth_end', 6, 2);
            $table->decimal('advance', 6, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['pile_id', 'date']);
        });

        // Vaciado de concreto (uno por pila)
        Schema::create('pile_pours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pile_id')->unique()->constrained('piles')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('theoretical_volume', 8, 2)->nullable();
            $table->decimal('actual_volume', 8, 2)->nullable();
            $table->string('fc', 50)->nullable();
            $table->string('slump', 50)->nullable();
            $table->string('remision', 100)->nullable();
            $table->string('supplier', 150)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pile_pours');
        Schema::dropIfExists('pile_progress_logs');
        Schema::dropIfExists('piles');
        Schema::dropIfExists('pile_strata');
        Schema::dropIfExists('pile_layouts');
    }
};
