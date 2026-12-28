<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a category-12 score was given for, in the words of the deputy who gave it.
     */
    public function up(): void
    {
        Schema::table('kpi_special_scores', function (Blueprint $table) {
            $table->string('note', 500)->nullable()->after('points');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kpi_special_scores', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
