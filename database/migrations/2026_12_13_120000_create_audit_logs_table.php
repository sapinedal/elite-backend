<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditoría transversal: quién hizo qué, cuándo y qué valores cambió, por proyecto,
 * centro de costos (torre) y registro (pila, contrato, póliza, documento…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('module', 40);
            $table->string('action', 40);
            $table->nullableMorphs('auditable');
            $table->nullableMorphs('parent');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('tower_id')->nullable();
            $table->string('subject_label')->nullable();
            $table->text('description');
            $table->json('changes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['project_id', 'created_at']);
            $table->index(['tower_id', 'created_at']);
            $table->index(['module', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
