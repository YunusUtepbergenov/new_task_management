<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Item 1.1, which the final methodology (KPI_mezonlari_2026, 21.12) merges the note and the
     * analytical note into, and which takes the tasks of the items it drops.
     */
    private const MERGED_ITEM_ID = 101;

    private const MERGED_CATEGORY_ID = 1;

    /**
     * Items the final methodology drops, as the methodology migration added them, so down() can
     * bring them back: 1.2 merges into 1.1, and 1.6, 1.9 and 8.2 are no longer scored apart.
     *
     * @var list<array{id: int, kpi_category_id: int, code: string, name: string, name_uz: string, max_score: int}>
     */
    private const DROPPED_ITEMS = [
        ['id' => 102, 'kpi_category_id' => 1, 'code' => '1.2', 'name' => '1.2. Подготовка аналитической записки', 'name_uz' => '1.2. Ахборот-таҳлилий маълумотнома (аналитическая записка)', 'max_score' => 20],
        ['id' => 106, 'kpi_category_id' => 1, 'code' => '1.6', 'name' => '1.6. Ежемесячные (ежеквартальные) аналитические справки и таблицы по отраслям', 'name_uz' => '1.6. Тармоқлар бўйича ойлик (чораклик) таҳлилий маълумотномалар ва жадваллар', 'max_score' => 25],
        ['id' => 109, 'kpi_category_id' => 1, 'code' => '1.9', 'name' => '1.9. Подготовка сравнительных таблиц', 'name_uz' => '1.9. Таққослама жадваллар тайёрлаш', 'max_score' => 20],
        ['id' => 136, 'kpi_category_id' => 8, 'code' => '8.2', 'name' => '8.2. Подготовка аналитической справки по опросу', 'name_uz' => '8.2. Сўровнома бўйича таҳлилий маълумотнома тайёрлаш', 'max_score' => 25],
    ];

    /**
     * Items numbered again to close the gaps the dropped items leave, in the methodology's
     * order: id => [code before, code after].
     *
     * @var array<int, array{string, string}>
     */
    private const RENUMBERED = [
        103 => ['1.3', '1.2'],
        104 => ['1.4', '1.3'],
        105 => ['1.5', '1.4'],
        107 => ['1.7', '1.5'],
        108 => ['1.8', '1.6'],
        110 => ['1.10', '1.7'],
        137 => ['8.3', '8.2'],
        138 => ['8.4', '8.3'],
    ];

    /**
     * Items the final methodology words or scores differently: id => the columns after and
     * before. Category 3 now covers field studies of regions, and 7.9 covers SMM for up to 20.
     *
     * @var array<int, array{new: array<string, string|int>, old: array<string, string|int>}>
     */
    private const CHANGED_ITEMS = [
        101 => [
            'new' => ['name' => '1.1. Подготовка докладной записки или информационно-аналитического материала', 'name_uz' => '1.1. Маълумотнома, ахборот-таҳлилий маълумот тайёрлаш'],
            'old' => ['name' => '1.1. Подготовка докладной записки', 'name_uz' => '1.1. Маълумотнома (докладная записка) тайёрлаш'],
        ],
        114 => [
            'new' => ['name' => '3. Выездное изучение регионов или районов и организационные вопросы', 'name_uz' => '3. Ҳудудлар ёки туманлар жойига чиқиб ўрганиш ва ташкилий масалалар'],
            'old' => ['name' => '3. Разработка дорожных карт и предложений по экономическому развитию регионов или районов (в рамках командировки)', 'name_uz' => '3. Ҳудудлар ёки туманларни (хизмат сафари доирасида) иқтисодий ривожлантириш бўйича йўл хариталари ва таклифлар ишлаб чиқиш'],
        ],
        120 => [
            'new' => ['name_uz' => '6.2. Вазирлик ва идоралар томонидан ишлаб чиқилган норматив-ҳуқуқий ҳужжатлар лойиҳаси бўйича хулоса ва таклифлар бериш'],
            'old' => ['name_uz' => '6.2. Вазирлик ва идоралар томонидан ишлаб чиқилган норматив-ҳуқуқий ҳужжатлар лойиҳаси бўйича тегишли хулоса ва таклифлар бериш'],
        ],
        129 => [
            'new' => ['name' => '7.9. Работа со СМИ и SMM', 'name_uz' => '7.9. ОАВ билан ишлаш ва SMM', 'max_score' => 20],
            'old' => ['name' => '7.9. Работа со СМИ (рассылка)', 'name_uz' => '7.9. ОАВ билан ишлаш (рассылка)', 'max_score' => 10],
        ],
    ];

    /**
     * Categories the final methodology renames: id => the names after and before.
     *
     * @var array<int, array{new: array{name: string, name_uz: string}, old: array{name: string, name_uz: string}}>
     */
    private const CHANGED_CATEGORIES = [
        3 => [
            'new' => self::CHANGED_ITEMS[114]['new'],
            'old' => self::CHANGED_ITEMS[114]['old'],
        ],
    ];

    /**
     * The item of category 12, especially important assignments. A deputy now scores it once a
     * month for each employee instead of on tasks, so new tasks no longer get it.
     */
    private const MONTHLY_ITEM_ID = 147;

    /**
     * Move the tasks and repeat rules of the dropped items to 1.1, which no score given under
     * them exceeds, then drop the items, number the rest again and apply the new wording.
     */
    public function up(): void
    {
        $droppedIds = array_column(self::DROPPED_ITEMS, 'id');

        DB::transaction(function () use ($droppedIds): void {
            DB::table('tasks')->whereIn('score_id', $droppedIds)
                ->update(['score_id' => self::MERGED_ITEM_ID, 'kpi_category_id' => self::MERGED_CATEGORY_ID]);
            DB::table('repeats')->whereIn('score_id', $droppedIds)->update(['score_id' => self::MERGED_ITEM_ID]);

            DB::table('scores')->whereIn('id', $droppedIds)->delete();

            foreach (self::RENUMBERED as $id => [$before, $after]) {
                $this->renumber($id, $before, $after);
            }

            $this->applyChanges('new');

            DB::table('scores')->where('id', self::MONTHLY_ITEM_ID)->update(['is_active' => false, 'updated_at' => now()]);
        });

        $this->forgetCachedLists();
    }

    /**
     * Bring back the previous items and wording. Tasks and repeat rules moved to 1.1 stay there.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('scores')->where('id', self::MONTHLY_ITEM_ID)->update(['is_active' => true, 'updated_at' => now()]);

            $this->applyChanges('old');

            foreach (array_reverse(self::RENUMBERED, true) as $id => [$before, $after]) {
                $this->renumber($id, $after, $before);
            }

            $now = now();

            DB::table('scores')->insert(array_map(
                fn (array $item): array => $item + ['min_score' => 0, 'limit' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                self::DROPPED_ITEMS,
            ));
        });

        $this->forgetCachedLists();
    }

    /**
     * Give an item another code, and its names the matching number.
     */
    private function renumber(int $id, string $from, string $to): void
    {
        $item = DB::table('scores')->where('id', $id)->first(['name', 'name_uz']);

        if ($item === null) {
            return;
        }

        $swap = fn (?string $name): ?string => $name !== null && Str::startsWith($name, $from.'. ')
            ? $to.'. '.Str::after($name, $from.'. ')
            : $name;

        DB::table('scores')->where('id', $id)->update([
            'code' => $to,
            'name' => $swap($item->name),
            'name_uz' => $swap($item->name_uz),
            'updated_at' => now(),
        ]);
    }

    private function applyChanges(string $version): void
    {
        foreach (self::CHANGED_ITEMS as $id => $columns) {
            DB::table('scores')->where('id', $id)->update($columns[$version] + ['updated_at' => now()]);
        }

        foreach (self::CHANGED_CATEGORIES as $id => $names) {
            DB::table('kpi_categories')->where('id', $id)->update($names[$version] + ['updated_at' => now()]);
        }
    }

    /**
     * Query-builder writes fire no model events, so the cached lists the task forms read must be
     * dropped here; otherwise the forms show the previous items for up to a day.
     */
    private function forgetCachedLists(): void
    {
        Cache::forget('scores:all');
        Cache::forget('kpi_categories:all');
    }
};
