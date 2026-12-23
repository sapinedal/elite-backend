<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de obra: un registro por día y por centro de costos (torre), con fotos y documentos en el S3.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tower_id')->constrained('towers')->restrictOnDelete();
            $table->date('date');
            $table->string('weather', 30)->nullable();
            $table->json('personnel')->nullable(); // [{role, count}]
            $table->unsignedInteger('personnel_total')->default(0);
            $table->text('activities');
            $table->text('news')->nullable(); // novedades: alimentan «Últimas novedades» del tablero
            $table->text('observations')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tower_id', 'date']);
        });

        Schema::create('site_log_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_log_id')->constrained('site_logs')->cascadeOnDelete();
            $table->string('file_path', 700);
            $table->string('name');
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_log_attachments');
        Schema::dropIfExists('site_logs');
    }
};
