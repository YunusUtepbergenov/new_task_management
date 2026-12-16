<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A repeat rule's own category, used instead of its template task's when set. The template
     * is a real task from an earlier month, so its category stays as it was scored.
     */
    public function up(): void
    {
        Schema::table('repeats', function (Blueprint $table) {
            $table->foreignId('score_id')->nullable()->after('task_id')->constrained('scores');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('repeats', function (Blueprint $table) {
            $table->dropConstrainedForeignId('score_id');
        });
    }
};
