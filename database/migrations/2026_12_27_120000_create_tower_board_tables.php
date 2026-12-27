<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tablero resumen por centro de costos: datos y metas que se registran a mano, memorias de cantidades y ruta al 100 %. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tower_boards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->unique()->constrained('towers')->cascadeOnDelete();
            $table->json('budget')->nullable();     // {value, version, supplies, chapters}
            $table->json('indicators')->nullable(); // {clave: {value, target, limit, note}}
            $table->timestamps();
        });

        Schema::create('quantity_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->constrained('towers')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('path', 1024);
            $table->string('status', 20); // conforme | por_confirmar | apoyo
            $table->timestamps();
        });

        Schema::create('roadmap_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('status', 20); // listo | en_curso | por_desarrollar
            $table->timestamps();
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roadmap_items');
        Schema::dropIfExists('quantity_memories');
        Schema::dropIfExists('tower_boards');
    }
};
