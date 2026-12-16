<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('scores', function (Blueprint $table) {
            $table->foreignId('kpi_category_id')->nullable()->after('id')->constrained('kpi_categories');
            $table->string('code')->nullable()->unique()->after('kpi_category_id');
            $table->string('name_uz')->nullable()->after('name');
            $table->boolean('is_active')->default(true)->after('limit');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('scores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kpi_category_id');
            $table->dropUnique(['code']);
            $table->dropColumn(['code', 'name_uz', 'is_active']);
        });
    }
};
