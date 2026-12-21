<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Category 12 of the methodology, especially important assignments and complex tasks: a
     * deputy scores it once a month for each employee, for all such work together, before the
     * month closes. A closed month keeps the score in its results.
     */
    public function up(): void
    {
        Schema::create('kpi_special_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kpi_period_id')->constrained('kpi_periods')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('points', 5, 2);
            $table->foreignId('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['kpi_period_id', 'user_id']);
        });

        Schema::table('kpi_period_results', function (Blueprint $table) {
            $table->decimal('special_points', 5, 2)->default(0)->after('points');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kpi_period_results', function (Blueprint $table) {
            $table->dropColumn('special_points');
        });

        Schema::dropIfExists('kpi_special_scores');
    }
};
