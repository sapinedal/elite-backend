<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Programación de obra (Gantt) por centro de costos. Una actividad puede tener varias tareas del Kanban:
 * su avance ejecutado es el promedio del avance de esas tareas; sin tareas, se registra a mano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->constrained('towers')->restrictOnDelete();
            $table->string('name');
            $table->string('chapter', 120)->nullable(); // capítulo o especialidad: Fundaciones, Estructura…
            $table->string('type', 20)->default('activity'); // activity | milestone
            $table->date('start_date');
            $table->date('end_date');
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('progress')->default(0); // avance manual, si no tiene tareas
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tower_id', 'start_date']);
        });

        // Dependencias fin-comienzo: la actividad empieza cuando termina la predecesora
        Schema::create('schedule_dependencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained('schedule_activities')->cascadeOnDelete();
            $table->foreignId('predecessor_id')->constrained('schedule_activities')->cascadeOnDelete();
            $table->unique(['activity_id', 'predecessor_id']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->unsignedTinyInteger('progress')->default(0);
            $table->foreignId('schedule_activity_id')->nullable()->constrained('schedule_activities')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('schedule_activity_id');
            $table->dropColumn('progress');
        });
        Schema::dropIfExists('schedule_dependencies');
        Schema::dropIfExists('schedule_activities');
    }
};
