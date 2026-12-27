<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menú de documentos del proyecto (rutas configurables por proyecto y centro de costos) y
 * cortes mensuales del comparativo de gerencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_document_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            // null = documento de todo el proyecto
            $table->foreignId('tower_id')->nullable()->constrained('towers')->nullOnDelete();
            $table->string('module', 40);
            $table->string('label', 150);
            $table->string('kind', 10); // folder | file | url
            $table->string('target', 1024);
            $table->unsignedInteger('sort_order')->default(0);
            // Si se define, solo esa persona puede modificar el archivo o la carpeta en el repositorio
            $table->foreignId('editor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'module']);
        });

        Schema::create('cost_comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->constrained('towers')->cascadeOnDelete();
            $table->date('period'); // primer día del mes
            $table->string('source_path', 1024);
            $table->json('data');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tower_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_comparisons');
        Schema::dropIfExists('project_document_links');
    }
};
