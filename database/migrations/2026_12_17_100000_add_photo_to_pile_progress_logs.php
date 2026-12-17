<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto opcional del registro diario de excavación (independiente del soporte de mochos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pile_progress_logs', function (Blueprint $table) {
            $table->string('photo_path')->nullable()->after('support_name');
            $table->string('photo_name')->nullable()->after('photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('pile_progress_logs', function (Blueprint $table) {
            $table->dropColumn(['photo_path', 'photo_name']);
        });
    }
};
