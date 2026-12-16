<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Names the user corrected after reviewing the methodology items, by item code: 1.8 now
     * says how a digest is scored, and 1.10 is a compilation ("свод") of materials, not a
     * generalization. "old" keeps the names they replace, for down().
     *
     * @var array<string, array{new: array{name: string, name_uz: string}, old: array{name: string, name_uz: string}}>
     */
    private const NAMES = [
        '1.8' => [
            'new' => [
                'name' => '1.8. Подготовка дайджеста (по типу дайджеста): с реализацией — 10 баллов, без реализации — 2 балла',
                'name_uz' => '1.8. Дайджест тайёрлаш (дайджест тури бўйича): реализация бўлса — 10 балл, бўлмаса — 2 балл',
            ],
            'old' => [
                'name' => '1.8. Подготовка дайджеста (по типу дайджеста)',
                'name_uz' => '1.8. Дайджест тайёрлаш (дайджест тури бўйича)',
            ],
        ],
        '1.10' => [
            'new' => [
                'name' => '1.10. Свод материалов',
                'name_uz' => '1.10. Материалларни умумлаштириш',
            ],
            'old' => [
                'name' => '1.10. Обобщение материалов',
                'name_uz' => '1.10. Материалларни умумлаштириш',
            ],
        ],
    ];

    public function up(): void
    {
        $this->rename('new');
    }

    public function down(): void
    {
        $this->rename('old');
    }

    /**
     * Query-builder writes fire no model events, so the cached item list the task window reads
     * is dropped here; otherwise it shows the previous names for up to a day.
     */
    private function rename(string $version): void
    {
        foreach (self::NAMES as $code => $names) {
            DB::table('scores')->where('code', $code)->update($names[$version] + ['updated_at' => now()]);
        }

        Cache::forget('scores:all');
    }
};
