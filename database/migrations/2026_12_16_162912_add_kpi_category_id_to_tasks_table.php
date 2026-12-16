<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A 2026 methodology task is created with only its category; the head picks the item, the
     * task's "score_id", when scoring it. Tasks that already have an item take that item's
     * category.
     */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('kpi_category_id')->nullable()->after('score_id')->constrained('kpi_categories');
        });

        $itemsByCategory = DB::table('scores')
            ->whereNotNull('kpi_category_id')
            ->get(['id', 'kpi_category_id'])
            ->groupBy('kpi_category_id');

        foreach ($itemsByCategory as $categoryId => $items) {
            DB::table('tasks')
                ->whereIn('score_id', $items->pluck('id'))
                ->update(['kpi_category_id' => $categoryId]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kpi_category_id');
        });
    }
};
