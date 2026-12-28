<?php

namespace App\Services;

use App\Models\KpiCategory;
use App\Models\KpiPenalty;
use App\Models\KpiPeriod;
use App\Models\KpiPeriodResult;
use App\Models\KpiSpecialScore;
use App\Models\Scores;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Monthly KPI of the research staff and the journal's editors under the 2026 methodology.
 *
 * A month counts the scores of the confirmed tasks due in it, and of those due earlier but
 * confirmed after their own month closed, and the category-12 score a deputy gave for it. It
 * takes 10 points for each task that turned late and no earlier month took points for, and
 * whatever deputies took in it. Closing the month records the tasks and late tasks it took, so
 * no later month takes them again, and keeps every employee's result as it was.
 */
class KpiCalculator
{
    /**
     * The month being scored now: the earliest one not closed yet.
     */
    public function currentPeriod(): KpiPeriod
    {
        return KpiPeriod::query()->whereNull('closed_at')->orderBy('month')->firstOrFail();
    }

    /**
     * Every research employee's result for the month: as recorded when it closed, or as it
     * stands now while it is open.
     *
     * @return Collection<int, KpiPeriodResult>
     */
    public function results(KpiPeriod $period): Collection
    {
        if ($period->isClosed()) {
            return $period->results()->with('user.sector')->get();
        }

        $staff = $this->staff();

        return $this->tally($period, $staff, $this->openFigures($period, $staff));
    }

    /**
     * The month's results in the order of the sectors, each sector's employees by role as the
     * config lists the roles, the head or senior editor first, then by name.
     *
     * @return Collection<int, KpiPeriodResult>
     */
    public function resultsBySector(KpiPeriod $period): Collection
    {
        $roleOrder = array_flip(config('kpi.staff_role_ids'));

        return $this->results($period)
            ->sortBy([
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => ($a->user->sector_id ?? PHP_INT_MAX) <=> ($b->user->sector_id ?? PHP_INT_MAX),
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => ($roleOrder[$a->user->role_id] ?? PHP_INT_MAX) <=> ($roleOrder[$b->user->role_id] ?? PHP_INT_MAX),
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => strcmp($a->user->name, $b->user->name),
            ])
            ->values();
    }

    /**
     * The month's results as one list, the highest score first, then by name.
     *
     * @return Collection<int, KpiPeriodResult>
     */
    public function resultsByScore(KpiPeriod $period): Collection
    {
        return $this->results($period)
            ->sortBy([
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => $b->score <=> $a->score,
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => strcmp($a->user->name, $b->user->name),
            ])
            ->values();
    }

    /**
     * What the month takes from one employee: the tasks whose scores it counts, the late tasks
     * it takes points for, the penalties deputies gave in it and the category-12 score.
     *
     * @return array{counted: Collection<int, Task>, late: Collection<int, Task>, penalties: Collection<int, KpiPenalty>, special: ?KpiSpecialScore}
     */
    public function breakdown(KpiPeriod $period, User $user): array
    {
        $counted = $period->isClosed() ? $period->tasks()->getQuery() : $this->countedTasks($period);
        $late = $period->isClosed()
            ? Task::query()->whereHas('kpiPenalties', fn (Builder $query) => $query->whereBelongsTo($period, 'period')->where('type', KpiPenalty::LATE))
            : $this->lateTasks();

        return [
            'counted' => $counted
                ->where('user_id', $user->id)
                ->with(['score', 'kpiCategory'])
                ->orderByRaw('COALESCE(extended_deadline, deadline)')
                ->get(),
            'late' => $late
                ->where('user_id', $user->id)
                ->orderByRaw('COALESCE(extended_deadline, deadline)')
                ->get(),
            'penalties' => $period->penalties()
                ->where('user_id', $user->id)
                ->where('type', KpiPenalty::MANUAL)
                ->with(['task', 'createdBy'])
                ->get(),
            'special' => $period->specialScores()
                ->where('user_id', $user->id)
                ->with('givenBy')
                ->first(),
        ];
    }

    /**
     * A deputy scores the especially important assignments and complex tasks an employee did in
     * the open month, category 12, all of them together, and notes what the score is for. No
     * score takes back the one given, with its note.
     *
     * @throws DomainException when the month is closed, the employee is not research staff, the
     *                         score is not between 0 and the category's maximum, or the note is
     *                         too long
     */
    public function giveSpecialScore(KpiPeriod $period, User $employee, ?float $points, User $givenBy, ?string $note = null): void
    {
        DB::transaction(function () use ($period, $employee, $points, $givenBy, $note): void {
            $month = KpiPeriod::query()->lockForUpdate()->findOrFail($period->id);

            if ($month->isClosed()) {
                throw new DomainException(__('kpi.month_already_closed'));
            }

            if (! $this->staffQuery()->whereKey($employee->id)->exists()) {
                throw new DomainException(__('kpi.not_research_staff'));
            }

            if ($points === null) {
                $month->specialScores()->where('user_id', $employee->id)->delete();

                return;
            }

            $maxPoints = config('kpi.special_score_max');

            if ($points < 0 || $points > $maxPoints) {
                throw new DomainException(__('kpi.score_out_of_range', ['max' => $maxPoints]));
            }

            $note = trim((string) $note);

            if (mb_strlen($note) > KpiSpecialScore::NOTE_MAX_LENGTH) {
                throw new DomainException(__('kpi.note_too_long', ['max' => KpiSpecialScore::NOTE_MAX_LENGTH]));
            }

            $month->specialScores()->updateOrCreate(
                ['user_id' => $employee->id],
                ['points' => round($points, 2), 'note' => $note === '' ? null : $note, 'given_by' => $givenBy->id],
            );
        });
    }

    /**
     * A deputy takes points from an employee for one of the tasks the open month counts.
     *
     * @throws DomainException when the month is closed, does not count the task, or a deputy
     *                         penalized the task already
     */
    public function penalize(KpiPeriod $period, Task $task, User $givenBy): KpiPenalty
    {
        return DB::transaction(function () use ($period, $task, $givenBy): KpiPenalty {
            $month = $this->lockOpenMonthCounting($period, $task);

            if ($task->kpiPenalties()->where('type', KpiPenalty::MANUAL)->exists()) {
                throw new DomainException(__('kpi.task_already_penalized'));
            }

            return $month->penalties()->create([
                'user_id' => $task->user_id,
                'task_id' => $task->id,
                'type' => KpiPenalty::MANUAL,
                'points' => config('kpi.deputy_penalty'),
                'created_by' => $givenBy->id,
            ]);
        });
    }

    /**
     * A deputy changes the score of one of the tasks the open month counts, and the task's
     * history keeps the change.
     *
     * @throws DomainException when the month is closed or does not count the task, or the
     *                         score is not between 0 and the task's maximum
     */
    public function changeScore(KpiPeriod $period, Task $task, float $score, User $changedBy): void
    {
        DB::transaction(function () use ($period, $task, $score, $changedBy): void {
            $this->lockOpenMonthCounting($period, $task);

            $maxScore = $task->maxScore();

            if ($maxScore === null) {
                throw new DomainException(__('kpi.task_without_max_score'));
            }

            if ($score < 0 || $score > $maxScore) {
                throw new DomainException(__('kpi.score_out_of_range', ['max' => $maxScore]));
            }

            $previous = (float) $task->total;
            $task->update(['total' => round($score, 2)]);

            TaskLog::create([
                'task_id' => $task->id,
                'user_id' => $changedBy->id,
                'action' => 'score_changed',
                'description' => __('notifications.log_score_changed').' '.$this->formatScore($previous).' → '.$this->formatScore($task->total),
            ]);
        });
    }

    /**
     * A deputy moves one of the tasks the open month counts to another category, and the task's
     * history keeps the change. Scores stay as given, so they must fit the new category. A task
     * given to several employees has one category, so it changes for all of them, except those
     * whose score a closed month has counted.
     *
     * @throws DomainException when the month is closed or does not count the task, the category
     *                         is not offered, or a score given does not fit it
     */
    public function changeCategory(KpiPeriod $period, Task $task, string $category, User $changedBy): void
    {
        DB::transaction(function () use ($period, $task, $category, $changedBy): void {
            $this->lockOpenMonthCounting($period, $task);

            $newItem = (new TaskService())->scoresList()->firstWhere('id', (int) $category);

            if ($newItem === null) {
                throw new DomainException(__('kpi.category_not_offered'));
            }

            $tasks = $task->group_id
                ? Task::query()->where('group_id', $task->group_id)->whereNull('kpi_period_id')->with(['score', 'kpiCategory', 'user'])->lockForUpdate()->get()
                : new Collection([$task]);

            foreach ($tasks as $member) {
                if ($member->total !== null && ($member->total < $newItem->min_score || $member->total > $newItem->max_score)) {
                    throw new DomainException(__('kpi.score_does_not_fit_category', [
                        'score' => $this->formatScore($member->total),
                        'max' => $newItem->max_score,
                        'name' => $member->user?->name ?? '—',
                    ]));
                }
            }

            foreach ($tasks->where('score_id', '!=', $newItem->id) as $member) {
                $previous = $member->score ?? $member->kpiCategory;
                $member->update(TaskService::categoryColumns((string) $newItem->id));

                TaskLog::create([
                    'task_id' => $member->id,
                    'user_id' => $changedBy->id,
                    'action' => 'category_changed',
                    'description' => __('notifications.log_category_changed').' '.$this->categoryLabel($previous).' → '.$this->categoryLabel($newItem),
                ]);
            }
        });
    }

    /**
     * Take back a deputy's penalty while its month is open.
     *
     * @throws DomainException when the month is closed
     */
    public function withdraw(KpiPenalty $penalty): void
    {
        DB::transaction(function () use ($penalty): void {
            if (KpiPeriod::query()->lockForUpdate()->findOrFail($penalty->kpi_period_id)->isClosed()) {
                throw new DomainException(__('kpi.month_already_closed'));
            }

            $penalty->delete();
        });
    }

    /**
     * Close the month: mark the tasks it counted, record the late tasks it took points for,
     * save every employee's result and open the next month.
     *
     * @throws DomainException when the month is closed already, has not begun, or an earlier
     *                         one is still open
     */
    public function close(KpiPeriod $period, User $closedBy): void
    {
        DB::transaction(function () use ($period, $closedBy): void {
            $month = KpiPeriod::query()->lockForUpdate()->findOrFail($period->id);

            if ($month->isClosed()) {
                throw new DomainException(__('kpi.month_already_closed'));
            }

            if ($month->month->isFuture()) {
                throw new DomainException(__('kpi.month_not_started'));
            }

            if (KpiPeriod::query()->whereNull('closed_at')->where('month', '<', $month->month->toDateString())->exists()) {
                throw new DomainException(__('kpi.earlier_month_open'));
            }

            $staff = $this->staff();
            $figures = $this->openFigures($month, $staff);

            Task::query()->whereKey($figures['counted']->modelKeys())->update(['kpi_period_id' => $month->id]);

            foreach ($figures['late'] as $task) {
                $month->penalties()->create([
                    'user_id' => $task->user_id,
                    'task_id' => $task->id,
                    'type' => KpiPenalty::LATE,
                    'points' => config('kpi.late_penalty'),
                ]);
            }

            $this->tally($month, $staff, $figures)->each->save();

            $month->update(['closed_at' => now(), 'closed_by' => $closedBy->id]);

            KpiPeriod::query()->firstOrCreate(['month' => $month->end()->toDateString()]);
        });

        $period->refresh();
    }

    /**
     * The bonus a month's score earns, in percent: its share of the full bonus, which takes
     * 100 points, and none for a score below zero.
     */
    public function bonusPercent(float $score): float
    {
        $fullScore = config('kpi.full_bonus_score');

        return round(min(max($score, 0), $fullScore) / $fullScore * config('kpi.max_bonus_percent'), 2);
    }

    /**
     * The employees KPI is calculated for: the research staff and the journal's editors not on
     * leave.
     *
     * @return Collection<int, User>
     */
    private function staff(): Collection
    {
        return $this->staffQuery()->with('sector')->orderBy('name')->get();
    }

    private function staffQuery(): Builder
    {
        return User::query()
            ->whereIn('role_id', config('kpi.staff_role_ids'))
            ->where('leave', 0);
    }

    /**
     * Lock the month, which must still be open and count the research employee's task.
     *
     * @throws DomainException when the month is closed or does not count the task
     */
    private function lockOpenMonthCounting(KpiPeriod $period, Task $task): KpiPeriod
    {
        $month = KpiPeriod::query()->lockForUpdate()->findOrFail($period->id);

        if ($month->isClosed()) {
            throw new DomainException(__('kpi.month_already_closed'));
        }

        $counted = $this->countedTasks($month)
            ->whereIn('user_id', $this->staffQuery()->select('id'))
            ->whereKey($task->id)
            ->exists();

        if (! $counted) {
            throw new DomainException(__('kpi.task_not_counted'));
        }

        return $month;
    }

    /**
     * A category in the task's history: its number in the methodology, or its shortened name.
     */
    private function categoryLabel(Scores|KpiCategory|null $category): string
    {
        return $category?->code ?? Str::limit($category?->name ?? '—', 60);
    }

    private function formatScore(float $score): string
    {
        return rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.');
    }

    /**
     * The confirmed methodology tasks an open month counts: due before it ends and counted by
     * no earlier month.
     */
    private function countedTasks(KpiPeriod $period): Builder
    {
        return Task::query()
            ->where('status', 'Выполнено')
            ->whereNotNull('total')
            ->whereNull('kpi_period_id')
            ->whereRaw('COALESCE(extended_deadline, deadline) >= ?', [config('kpi.start_date')])
            ->whereRaw('COALESCE(extended_deadline, deadline) < ?', [$period->end()->toDateString()]);
    }

    /**
     * The methodology tasks that turned late and no month has taken points for yet.
     */
    private function lateTasks(): Builder
    {
        return Task::query()
            ->where('overdue', 1)
            ->whereRaw('COALESCE(extended_deadline, deadline) >= ?', [config('kpi.start_date')])
            ->whereDoesntHave('kpiPenalties', fn (Builder $query) => $query->where('type', KpiPenalty::LATE));
    }

    /**
     * What an open month takes from its staff's work: the confirmed tasks it counts, the late
     * tasks no month has taken points for yet, the penalties deputies gave in it and their
     * category-12 scores.
     *
     * @param  Collection<int, User>  $staff
     * @return array{counted: Collection<int, Task>, late: Collection<int, Task>, penalties: Collection<int, KpiPenalty>, special: Collection<int, KpiSpecialScore>}
     */
    private function openFigures(KpiPeriod $period, Collection $staff): array
    {
        return [
            'counted' => $this->countedTasks($period)
                ->whereIn('user_id', $staff->modelKeys())
                ->get(['id', 'user_id', 'total']),
            'late' => $this->lateTasks()
                ->whereIn('user_id', $staff->modelKeys())
                ->get(['id', 'user_id']),
            'penalties' => $period->penalties()->where('type', KpiPenalty::MANUAL)->get(),
            'special' => $period->specialScores()->get(),
        ];
    }

    /**
     * Each employee's result from what the month takes.
     *
     * @param  Collection<int, User>  $staff
     * @param  array{counted: Collection<int, Task>, late: Collection<int, Task>, penalties: Collection<int, KpiPenalty>, special: Collection<int, KpiSpecialScore>}  $figures
     * @return Collection<int, KpiPeriodResult>
     */
    private function tally(KpiPeriod $period, Collection $staff, array $figures): Collection
    {
        $doneTasks = $figures['counted']->groupBy('user_id');
        $lateTasks = $figures['late']->countBy('user_id');
        $deputyPenalties = $figures['penalties']->groupBy('user_id')->map->sum('points');
        $specialScores = $figures['special']->pluck('points', 'user_id');

        return $staff->map(function (User $user) use ($period, $doneTasks, $lateTasks, $deputyPenalties, $specialScores): KpiPeriodResult {
            $done = $doneTasks->get($user->id) ?? new Collection();
            $points = round($done->sum('total'), 2);
            $special = round((float) $specialScores->get($user->id, 0), 2);
            $late = $lateTasks->get($user->id, 0);
            $penalty = $late * config('kpi.late_penalty') + $deputyPenalties->get($user->id, 0);
            $score = round($points + $special - $penalty, 2);

            return (new KpiPeriodResult([
                'kpi_period_id' => $period->id,
                'user_id' => $user->id,
                'done_tasks' => $done->count(),
                'points' => $points,
                'special_points' => $special,
                'late_tasks' => $late,
                'penalty' => $penalty,
                'score' => $score,
                'bonus_percent' => $this->bonusPercent($score),
            ]))->setRelation('user', $user);
        });
    }
}
