<?php

namespace App\Console\Commands;

use App\Models\Repeat;
use App\Models\Scores;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RemapKpiCategories extends Command
{
    protected $signature = 'kpi:remap-categories
        {--by= : Id of the user the task history names as the author of the change}
        {--dry-run : Report the changes without saving them}';

    protected $description = 'Move tasks due from the start of the 2026 KPI methodology, and repeat rules, from the replaced research categories to the methodology items';

    /**
     * Replaced research category id => code of the methodology item that takes its place, as
     * the final methodology numbers them. Category 46 (bonus coefficient) is retired and has no
     * successor; the tasks of category 47 move one by one, see ITEMS_BY_TASK.
     *
     * @var array<int, string>
     */
    private const ITEM_CODES = [
        1 => '1.1', 2 => '4', 3 => '5.1', 4 => '11', 5 => '1.1', 6 => '1.6', 7 => '1.1', 8 => '1.1',
        9 => '7.2', 10 => '1.4', 11 => '2.2', 12 => '2.2', 13 => '1.5', 14 => '8.1', 15 => '2.1', 16 => '7.5',
        17 => '1.7', 18 => '1.1', 19 => '11', 20 => '5.2', 21 => '11', 22 => '7.1', 23 => '11', 24 => '7.14',
        25 => '10', 26 => '7.7', 27 => '7.14', 28 => '7.13', 29 => '7.9', 30 => '7.9', 31 => '7.4', 32 => '7.8',
        33 => '7.11', 34 => '11', 35 => '2.1', 36 => '8.2', 37 => '1.1', 38 => '9.5', 39 => '9.2', 40 => '9.3',
        41 => '9.4', 42 => '6.1', 43 => '2.1', 44 => '11', 45 => '8.3', 48 => '11',
    ];

    /**
     * Category 47, especially important assignments. Its successor, category 12, is scored once
     * a month for each employee instead of on tasks, so its tasks move one by one to the item
     * their name fits.
     */
    private const IMPORTANT_TASKS_CATEGORY = 47;

    /**
     * Code of category 12's item, which tasks moved before category 12 left the tasks.
     */
    private const MONTHLY_ITEM_CODE = '12';

    /**
     * Tasks due from the start of the methodology that move to the item their name fits, chosen
     * by hand, whatever item they have now: task id => item code. They are the tasks of category
     * 47 (or already moved to category 12's item) and an index that the sector-notes category
     * sent to 1.1. Task 22585 is left out: its deadline 26.11.2062 is a typo for November.
     *
     * @var array<int, string>
     */
    private const ITEMS_BY_TASK = [
        22158 => '1.5', // Ишбилармонлик фаоллиги индекси (ИДА)
        22869 => '1.1', // Хусусийлаштирилиб, самарали ишлатилмай турган объектлар ... таклифлар
        22870 => '1.1', // the same, the group's second member
        22891 => '3', // Жомбой туманида озиқ-овқат маҳсулотлари заҳирасини ўрганиш
        22892 => '3', // Тойлоқ туманида ...
        22893 => '3', // Самарқанд туманида ...
        22895 => '1.1', // Электромобилларга ўтиш (Ж.Корея тажрибаси)
        22896 => '1.1', // ... (Хиндистон тажрибаси)
        22897 => '1.1', // ... (Вьетнам тажрибаси)
        22898 => '8.3', // Самарқанд вилоятидаги экспортер корхоналарни сўровномадан ўтказиш
    ];

    /**
     * Repeat rules that move to the item their name fits, chosen by hand, whatever item they
     * have now: rule id => item code. The index rules belong under 1.5, not under 1.1 where the
     * sector-notes category sent them.
     *
     * @var array<int, string>
     */
    private const ITEMS_BY_REPEAT = [
        230 => '1.5', // Ишбилармонлик фаоллиги индекси (ИДА)
        231 => '1.5', // Банклар фаоллик индекси
    ];

    /**
     * Categories with a 1000-point maximum: a score given under them is kept, up to the new
     * item's maximum, instead of being scaled down.
     *
     * @var list<int>
     */
    private const SCORE_KEPT_CATEGORIES = [47, 48];

    /**
     * Categories whose weekly repeat rules become monthly, because the methodology scores social
     * media and agency mailings once a month.
     *
     * @var list<int>
     */
    private const MONTHLY_CATEGORIES = [28, 30];

    /**
     * Due day of the rules made monthly, so the task is confirmed before the month closes
     * around the 25th.
     */
    private const MONTHLY_DUE_DAY = 20;

    private const RETIRED_CATEGORY = 46;

    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $author = User::find($this->option('by'));

        if (! $isDryRun && ! $author) {
            $this->error('Pass the user the task history should name: --by=<user id>.');

            return self::FAILURE;
        }

        $items = Scores::whereNotNull('code')->get()->keyBy('code');
        $missingCodes = collect(self::ITEM_CODES)->merge(self::ITEMS_BY_TASK)->merge(self::ITEMS_BY_REPEAT)->push(self::MONTHLY_ITEM_CODE)->unique()->diff($items->keys());

        if ($missingCodes->isNotEmpty()) {
            $this->error('Methodology items missing: '.$missingCodes->implode(', ').'. Run the migrations first.');

            return self::FAILURE;
        }

        $taskChanges = $this->taskChanges($items);
        $repeatChanges = $this->repeatChanges($items);

        $this->report($taskChanges, $repeatChanges);

        if ($isDryRun) {
            $this->warn('Dry run: nothing was saved.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($taskChanges, $repeatChanges, $author): void {
            $this->saveTaskChanges($taskChanges, $author);
            $this->saveRepeatChanges($repeatChanges);
        });

        $this->info("Moved {$taskChanges->count()} task(s) and {$repeatChanges->count()} repeat rule(s).");

        return self::SUCCESS;
    }

    /**
     * Tasks due from the methodology start that still use a replaced category, or that were
     * given an item by hand and are not on it yet, each with the item and score it moves to.
     *
     * @param  Collection<string, Scores>  $items
     * @return Collection<int, array{task: Task, item: Scores, new_total: ?float}>
     */
    private function taskChanges(Collection $items): Collection
    {
        $tasks = Task::query()
            ->with(['score', 'user:id,name'])
            ->where(fn (Builder $query) => $query
                ->whereIn('score_id', array_keys(self::ITEM_CODES))
                ->orWhereIn('id', array_keys(self::ITEMS_BY_TASK)))
            ->where('deadline', '>=', config('kpi.start_date'))
            ->orderBy('id')
            ->get()
            ->reject(fn (Task $task): bool => isset(self::ITEMS_BY_TASK[$task->id])
                && (int) $task->score_id === $items[self::ITEMS_BY_TASK[$task->id]]->id)
            ->values();

        $groupTotals = $tasks->whereNotNull('group_id')
            ->groupBy('group_id')
            ->map(fn (Collection $members): float => (float) $members->sum('total'));

        return $tasks->map(function (Task $task) use ($items, $groupTotals): array {
            $item = $items[self::ITEMS_BY_TASK[$task->id] ?? self::ITEM_CODES[$task->score_id]];

            return [
                'task' => $task,
                'item' => $item,
                'new_total' => $task->total === null ? null : $this->rescaledTotal(
                    (float) $task->total,
                    $task->score,
                    $item,
                    $task->group_id ? $groupTotals[$task->group_id] : (float) $task->total,
                ),
            ];
        })->values();
    }

    /**
     * The score on the item's scale, rounded down to the hundredth so that neither a task nor a
     * group's shared score exceeds the item's maximum. A score on category 12's item came from
     * category 47 and was kept, so it is kept again.
     */
    private function rescaledTotal(float $total, Scores $oldCategory, Scores $item, float $sharedTotal): float
    {
        $isKept = in_array((int) $oldCategory->id, self::SCORE_KEPT_CATEGORIES, true)
            || $oldCategory->code === self::MONTHLY_ITEM_CODE;

        $reference = $isKept
            ? max($sharedTotal, $item->max_score)
            : $oldCategory->max_score;

        // Hundredths as integers, so the rounding down is exact.
        return intdiv($this->hundredths($total) * $item->max_score * 100, $this->hundredths($reference)) / 100;
    }

    /**
     * Repeat rules whose template task uses a replaced category, and rules given an item by hand
     * that are not on it yet. The rule gets its own category, because the template is a task
     * from an earlier month and keeps the score it was given.
     *
     * @param  Collection<string, Scores>  $items
     * @return Collection<int, array{repeat: Repeat, from: int, item: Scores, to_monthly: bool}>
     */
    private function repeatChanges(Collection $items): Collection
    {
        return Repeat::query()
            ->with('task.user:id,name')
            ->where(fn (Builder $query) => $query
                ->whereNull('score_id')
                ->orWhereIn('id', array_keys(self::ITEMS_BY_REPEAT)))
            ->orderBy('id')
            ->get()
            ->map(function (Repeat $repeat) use ($items): ?array {
                $templateCategory = (int) $repeat->task?->score_id;
                $code = self::ITEMS_BY_REPEAT[$repeat->id] ?? self::ITEM_CODES[$templateCategory] ?? null;

                if ($code === null || (int) $repeat->score_id === $items[$code]->id) {
                    return null;
                }

                return [
                    'repeat' => $repeat,
                    'from' => (int) ($repeat->score_id ?? $templateCategory),
                    'item' => $items[$code],
                    'to_monthly' => $repeat->repeat === 'weekly'
                        && in_array($templateCategory, self::MONTHLY_CATEGORIES, true),
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * @param  Collection<int, array{task: Task, item: Scores, new_total: ?float}>  $taskChanges
     */
    private function saveTaskChanges(Collection $taskChanges, User $author): void
    {
        // The move is not an edit by anyone working on the task, so its "updated" time stays.
        Task::withoutTimestamps(function () use ($taskChanges, $author): void {
            foreach ($taskChanges as $change) {
                $description = $this->historyDescription($change);

                $change['task']->update([
                    'score_id' => $change['item']->id,
                    'total' => $change['new_total'],
                ]);

                TaskLog::create([
                    'task_id' => $change['task']->id,
                    'user_id' => $author->id,
                    'action' => 'kpi_remapped',
                    'description' => $description,
                ]);
            }
        });
    }

    /**
     * @param  Collection<int, array{repeat: Repeat, from: int, item: Scores, to_monthly: bool}>  $repeatChanges
     */
    private function saveRepeatChanges(Collection $repeatChanges): void
    {
        foreach ($repeatChanges as $change) {
            $change['repeat']->update(['score_id' => $change['item']->id] + ($change['to_monthly']
                ? ['repeat' => 'monthly', 'day' => self::MONTHLY_DUE_DAY]
                : []));
        }
    }

    /**
     * @param  array{task: Task, item: Scores, new_total: ?float}  $change
     */
    private function historyDescription(array $change): string
    {
        $description = __('notifications.log_kpi_remapped').' '.$this->categoryMove($change['task']->score_id, $change['item']);

        if ($change['task']->total !== null && (float) $change['task']->total !== $change['new_total']) {
            $description .= ', балл '.$this->scoreMove((float) $change['task']->total, $change['new_total']);
        }

        return $description;
    }

    /**
     * @param  Collection<int, array{task: Task, item: Scores, new_total: ?float}>  $taskChanges
     * @param  Collection<int, array{repeat: Repeat, from: int, item: Scores, to_monthly: bool}>  $repeatChanges
     */
    private function report(Collection $taskChanges, Collection $repeatChanges): void
    {
        $this->info('Tasks due from '.config('kpi.start_date').' on replaced categories: '.$taskChanges->count());

        $this->table(['Category', 'Becomes', 'Tasks', 'Scored'], $taskChanges
            ->groupBy(fn (array $change): string => sprintf('%05d-%05d', $change['task']->score_id, $change['item']->id))
            ->sortKeys()
            ->map(fn (Collection $changes): array => [
                Str::limit($changes->first()['task']->score->name, 50),
                Str::limit($changes->first()['item']->name, 50),
                $changes->count(),
                $changes->whereNotNull('new_total')->count(),
            ])
            ->values()
            ->all());

        $scoredChanges = $taskChanges->whereNotNull('new_total');

        if ($scoredChanges->isNotEmpty()) {
            $this->info('Scores already given, on the new scale:');
            $this->table(['Task', 'Assignee', 'Due', 'Category', 'Score'], $scoredChanges
                ->map(fn (array $change): array => [
                    $change['task']->id,
                    $change['task']->user?->name,
                    $change['task']->deadline,
                    $this->categoryMove($change['task']->score_id, $change['item']),
                    $this->scoreMove((float) $change['task']->total, $change['new_total']),
                ])
                ->all());
        }

        $this->info('Repeat rules on replaced categories: '.$repeatChanges->count());

        if ($repeatChanges->isNotEmpty()) {
            $this->table(['Rule', 'Assignee', 'Template task', 'Category', 'Schedule'], $repeatChanges
                ->map(fn (array $change): array => [
                    $change['repeat']->id,
                    $change['repeat']->task->user?->name,
                    Str::limit($change['repeat']->task->name, 40),
                    $this->categoryMove($change['from'], $change['item']),
                    $change['repeat']->repeat.', day '.$change['repeat']->day
                        .($change['to_monthly'] ? ' → monthly, day '.self::MONTHLY_DUE_DAY : ''),
                ])
                ->all());
        }

        $this->warnAboutWeeklyRulesKept($repeatChanges);
        $this->warnAboutInstancesOfRulesMadeMonthly($repeatChanges);
        $this->warnAboutRetiredCategory();
        $this->warnAboutImportantTasksWithoutItem();
    }

    /**
     * @param  Collection<int, array{repeat: Repeat, from: int, item: Scores, to_monthly: bool}>  $repeatChanges
     */
    private function warnAboutWeeklyRulesKept(Collection $repeatChanges): void
    {
        $weeklyRulesKept = $repeatChanges->filter(fn (array $change): bool => $change['repeat']->repeat === 'weekly' && ! $change['to_monthly']);

        if ($weeklyRulesKept->isNotEmpty()) {
            $this->warn('These rules stay weekly, so every week earns the item\'s points: '.$weeklyRulesKept
                ->map(fn (array $change): string => '#'.$change['repeat']->id.' ('.$this->categoryMove($change['from'], $change['item']).')')
                ->implode(', '));
        }
    }

    /**
     * @param  Collection<int, array{repeat: Repeat, from: int, item: Scores, to_monthly: bool}>  $repeatChanges
     */
    private function warnAboutInstancesOfRulesMadeMonthly(Collection $repeatChanges): void
    {
        $ruleIds = $repeatChanges->where('to_monthly', true)->map(fn (array $change): int => $change['repeat']->id);

        if ($ruleIds->isEmpty()) {
            return;
        }

        $instances = Task::query()
            ->whereIn('repeat_id', $ruleIds)
            ->where('deadline', '>=', config('kpi.start_date'))
            ->orderBy('deadline')
            ->orderBy('id')
            ->get(['id', 'deadline']);

        if ($instances->isNotEmpty()) {
            $this->warn('Weekly instances these rules already created stay; review them at the month close: '.$instances
                ->map(fn (Task $task): string => '#'.$task->id.' (due '.$task->deadline.')')
                ->implode(', '));
        }
    }

    private function warnAboutRetiredCategory(): void
    {
        $taskIds = Task::query()
            ->where('score_id', self::RETIRED_CATEGORY)
            ->where('deadline', '>=', config('kpi.start_date'))
            ->orderBy('id')
            ->pluck('id');

        if ($taskIds->isNotEmpty()) {
            $this->warn('Tasks on the retired category '.self::RETIRED_CATEGORY.' are not moved; pick their item by hand: #'.$taskIds->implode(', #'));
        }
    }

    private function warnAboutImportantTasksWithoutItem(): void
    {
        $monthlyItemId = Scores::where('code', self::MONTHLY_ITEM_CODE)->value('id');

        $tasks = Task::query()
            ->whereIn('score_id', [self::IMPORTANT_TASKS_CATEGORY, $monthlyItemId])
            ->whereKeyNot(array_keys(self::ITEMS_BY_TASK))
            ->where('deadline', '>=', config('kpi.start_date'))
            ->orderBy('id')
            ->get(['id', 'name']);

        if ($tasks->isNotEmpty()) {
            $this->warn('Tasks of category '.self::IMPORTANT_TASKS_CATEGORY.' or category 12 without an item in ITEMS_BY_TASK are not moved; choose their item by name: '.$tasks
                ->map(fn (Task $task): string => '#'.$task->id.' ('.Str::limit($task->name, 60).')')
                ->implode(', '));
        }
    }

    private function categoryMove(int $oldCategoryId, Scores $item): string
    {
        return $oldCategoryId.' → '.$item->code;
    }

    private function scoreMove(float $oldTotal, float $newTotal): string
    {
        return $this->formatScore($oldTotal).' → '.$this->formatScore($newTotal);
    }

    private function formatScore(float $score): string
    {
        return rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.');
    }

    private function hundredths(float $value): int
    {
        return (int) round($value * 100);
    }
}
