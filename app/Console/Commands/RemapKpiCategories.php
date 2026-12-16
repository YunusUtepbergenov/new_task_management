<?php

namespace App\Console\Commands;

use App\Models\Repeat;
use App\Models\Scores;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use Illuminate\Console\Command;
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
     * Replaced research category id => code of the methodology item that takes its place.
     * Category 46 (bonus coefficient) is retired and has no successor.
     *
     * @var array<int, string>
     */
    private const ITEM_CODES = [
        1 => '1.1', 2 => '4', 3 => '5.1', 4 => '11', 5 => '1.2', 6 => '1.8', 7 => '1.6', 8 => '1.9',
        9 => '7.2', 10 => '1.5', 11 => '2.2', 12 => '2.2', 13 => '1.7', 14 => '8.1', 15 => '2.1', 16 => '7.5',
        17 => '1.10', 18 => '1.9', 19 => '11', 20 => '5.2', 21 => '11', 22 => '7.1', 23 => '11', 24 => '7.14',
        25 => '10', 26 => '7.7', 27 => '7.14', 28 => '7.13', 29 => '7.9', 30 => '7.9', 31 => '7.4', 32 => '7.8',
        33 => '7.11', 34 => '11', 35 => '2.1', 36 => '8.3', 37 => '8.2', 38 => '9.5', 39 => '9.2', 40 => '9.3',
        41 => '9.4', 42 => '6.1', 43 => '2.1', 44 => '11', 45 => '8.4', 47 => '12', 48 => '11',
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
        $missingCodes = collect(self::ITEM_CODES)->unique()->diff($items->keys());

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
     * Tasks due from the methodology start that still use a replaced category, each with the item
     * and score it moves to.
     *
     * @param  Collection<string, Scores>  $items
     * @return Collection<int, array{task: Task, item: Scores, new_total: ?float}>
     */
    private function taskChanges(Collection $items): Collection
    {
        $tasks = Task::query()
            ->with(['score', 'user:id,name'])
            ->whereIn('score_id', array_keys(self::ITEM_CODES))
            ->where('deadline', '>=', config('kpi.start_date'))
            ->orderBy('id')
            ->get();

        $groupTotals = $tasks->whereNotNull('group_id')
            ->groupBy('group_id')
            ->map(fn (Collection $members): float => (float) $members->sum('total'));

        return $tasks->map(function (Task $task) use ($items, $groupTotals): array {
            $item = $items[self::ITEM_CODES[$task->score_id]];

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
     * group's shared score exceeds the item's maximum.
     */
    private function rescaledTotal(float $total, Scores $oldCategory, Scores $item, float $sharedTotal): float
    {
        $reference = in_array((int) $oldCategory->id, self::SCORE_KEPT_CATEGORIES, true)
            ? max($sharedTotal, $item->max_score)
            : $oldCategory->max_score;

        // Hundredths as integers, so the rounding down is exact.
        return intdiv($this->hundredths($total) * $item->max_score * 100, $this->hundredths($reference)) / 100;
    }

    /**
     * Repeat rules whose template task uses a replaced category. The rule gets its own category,
     * because the template is a task from an earlier month and keeps the score it was given.
     *
     * @param  Collection<string, Scores>  $items
     * @return Collection<int, array{repeat: Repeat, item: Scores, to_monthly: bool}>
     */
    private function repeatChanges(Collection $items): Collection
    {
        return Repeat::query()
            ->with('task.user:id,name')
            ->whereNull('score_id')
            ->orderBy('id')
            ->get()
            ->filter(fn (Repeat $repeat): bool => isset(self::ITEM_CODES[(int) $repeat->task?->score_id]))
            ->map(fn (Repeat $repeat): array => [
                'repeat' => $repeat,
                'item' => $items[self::ITEM_CODES[(int) $repeat->task->score_id]],
                'to_monthly' => $repeat->repeat === 'weekly'
                    && in_array((int) $repeat->task->score_id, self::MONTHLY_CATEGORIES, true),
            ])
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
     * @param  Collection<int, array{repeat: Repeat, item: Scores, to_monthly: bool}>  $repeatChanges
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
     * @param  Collection<int, array{repeat: Repeat, item: Scores, to_monthly: bool}>  $repeatChanges
     */
    private function report(Collection $taskChanges, Collection $repeatChanges): void
    {
        $this->info('Tasks due from '.config('kpi.start_date').' on replaced categories: '.$taskChanges->count());

        $this->table(['Category', 'Becomes', 'Tasks', 'Scored'], $taskChanges
            ->groupBy(fn (array $change): int => $change['task']->score_id)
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
                    $this->categoryMove($change['repeat']->task->score_id, $change['item']),
                    $change['repeat']->repeat.', day '.$change['repeat']->day
                        .($change['to_monthly'] ? ' → monthly, day '.self::MONTHLY_DUE_DAY : ''),
                ])
                ->all());
        }

        $this->warnAboutWeeklyRulesKept($repeatChanges);
        $this->warnAboutInstancesOfRulesMadeMonthly($repeatChanges);
        $this->warnAboutRetiredCategory();
    }

    /**
     * @param  Collection<int, array{repeat: Repeat, item: Scores, to_monthly: bool}>  $repeatChanges
     */
    private function warnAboutWeeklyRulesKept(Collection $repeatChanges): void
    {
        $weeklyRulesKept = $repeatChanges->filter(fn (array $change): bool => $change['repeat']->repeat === 'weekly' && ! $change['to_monthly']);

        if ($weeklyRulesKept->isNotEmpty()) {
            $this->warn('These rules stay weekly, so every week earns the item\'s points: '.$weeklyRulesKept
                ->map(fn (array $change): string => '#'.$change['repeat']->id.' ('.$this->categoryMove($change['repeat']->task->score_id, $change['item']).')')
                ->implode(', '));
        }
    }

    /**
     * @param  Collection<int, array{repeat: Repeat, item: Scores, to_monthly: bool}>  $repeatChanges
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
