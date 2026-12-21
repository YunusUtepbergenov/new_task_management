<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each employee's KPI for a closed month, kept as it was when the month closed, so later
     * changes to tasks don't change a month already paid.
     */
    public function up(): void
    {
        Schema::create('kpi_period_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kpi_period_id')->constrained('kpi_periods')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('done_tasks');
            $table->decimal('points', 8, 2);
            $table->unsignedSmallInteger('late_tasks');
            $table->unsignedInteger('penalty');
            $table->decimal('score', 8, 2);
            $table->decimal('bonus_percent', 5, 2);
            $table->timestamps();

            $table->unique(['kpi_period_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kpi_period_results');
    }
};
