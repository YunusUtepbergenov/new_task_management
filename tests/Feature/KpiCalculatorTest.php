<?php

namespace Tests\Feature;

use App\Models\KpiPenalty;
use App\Models\KpiPeriod;
use App\Models\KpiPeriodResult;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use App\Services\KpiCalculator;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KpiCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private function researcher(): User
    {
        return User::where('role_id', 3)->first();
    }

    private function deputy(): User
    {
        return User::where('role_id', 14)->first();
    }

    /**
     * December 2026, the methodology's first month, which the migrations open.
     */
    private function december(): KpiPeriod
    {
        return KpiPeriod::where('month', '2026-12-01')->firstOrFail();
    }

    /**
     * A task of the employee due in December 2026, confirmed with 10 points unless the
     * attributes say otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function task(User $user, array $attributes = []): Task
    {
        return Task::create($attributes + [
            'creator_id' => User::where('role_id', 2)->first()->id,
            'user_id' => $user->id,
            'sector_id' => $user->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'kpi_category_id' => 1,
            'name' => 'Докладная записка',
            'description' => 'Описание',
            'deadline' => '2026-12-15',
            'status' => 'Выполнено',
            'overdue' => 0,
            'total' => 10,
        ]);
    }

    /**
     * The employee's result for the month being scored now.
     */
    private function currentResult(User $user): KpiPeriodResult
    {
        $calculator = new KpiCalculator();

        return $calculator->results($calculator->currentPeriod())->firstWhere('user_id', $user->id);
    }

    public function test_a_month_counts_the_scores_of_the_confirmed_tasks_due_in_it(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['total' => 15]);
        $this->task($researcher, ['total' => 10.5, 'deadline' => '2026-12-31']);

        $result = $this->currentResult($researcher);

        $this->assertSame(2, $result->done_tasks);
        $this->assertSame(25.5, $result->points);
        $this->assertSame(25.5, $result->score);
        $this->assertSame(12.75, $result->bonus_percent);
    }

    public function test_a_month_does_not_count_unconfirmed_tasks(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['status' => 'Ждет подтверждения', 'total' => null]);

        $this->assertSame(0.0, $this->currentResult($researcher)->points);
    }

    public function test_a_task_due_next_month_waits_for_its_own_month(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['deadline' => '2027-01-05', 'total' => 20]);

        $this->assertSame(0.0, $this->currentResult($researcher)->points);
    }

    public function test_an_extended_deadline_decides_the_month_of_a_task(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['deadline' => '2026-12-20', 'extended_deadline' => '2027-01-10', 'total' => 20]);

        $this->assertSame(0.0, $this->currentResult($researcher)->points);
    }

    public function test_tasks_due_before_the_methodology_are_neither_counted_nor_penalized(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['deadline' => '2026-11-28', 'total' => 20, 'overdue' => 1]);

        $result = $this->currentResult($researcher);

        $this->assertSame(0.0, $result->points);
        $this->assertSame(0, $result->late_tasks);
    }

    public function test_each_late_task_takes_ten_points(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['total' => 10, 'overdue' => 1]);
        $this->task($researcher, ['status' => 'Выполняется', 'total' => null, 'overdue' => 1]);

        $result = $this->currentResult($researcher);

        $this->assertSame(10.0, $result->points);
        $this->assertSame(2, $result->late_tasks);
        $this->assertSame(20, $result->penalty);
        $this->assertSame(-10.0, $result->score);
        $this->assertSame(0.0, $result->bonus_percent);
    }

    /**
     * @return array<string, array{float, float}>
     */
    public static function bonuses(): array
    {
        return [
            'no score' => [0.0, 0.0],
            'part of the full score' => [37.0, 18.5],
            'the full score' => [100.0, 50.0],
            'above the full score' => [140.0, 50.0],
            'below zero' => [-10.0, 0.0],
        ];
    }

    #[DataProvider('bonuses')]
    public function test_the_bonus_is_half_a_percent_a_point_up_to_fifty_percent(float $score, float $bonus): void
    {
        $this->assertSame($bonus, (new KpiCalculator())->bonusPercent($score));
    }

    public function test_only_research_staff_on_duty_get_a_result(): void
    {
        $this->seed();
        $onLeave = User::where('role_id', 4)->first();
        $onLeave->forceFill(['leave' => 1])->save();

        $userIds = (new KpiCalculator())->results($this->december())->pluck('user_id');

        $this->assertContains($this->researcher()->id, $userIds);
        $this->assertContains(User::where('role_id', 2)->first()->id, $userIds);
        $this->assertNotContains($onLeave->id, $userIds);
        $this->assertNotContains($this->deputy()->id, $userIds);
    }

    public function test_a_deputy_penalty_takes_ten_points(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        KpiPenalty::factory()->create([
            'kpi_period_id' => $this->december()->id,
            'user_id' => $researcher->id,
            'task_id' => $this->task($researcher, ['total' => 20])->id,
            'created_by' => $this->deputy()->id,
        ]);

        $result = $this->currentResult($researcher);

        $this->assertSame([20.0, 10, 10.0], [$result->points, $result->penalty, $result->score]);
    }

    public function test_a_category_12_score_adds_to_the_month_and_closing_keeps_it(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['total' => 20]);
        $calculator = new KpiCalculator();
        $december = $this->december();

        $calculator->giveSpecialScore($december, $researcher, 35, $this->deputy());
        $result = $this->currentResult($researcher);

        $this->assertSame([20.0, 35.0, 55.0, 27.5], [$result->points, $result->special_points, $result->score, $result->bonus_percent]);
        $this->assertDatabaseHas('kpi_special_scores', ['kpi_period_id' => $december->id, 'user_id' => $researcher->id, 'given_by' => $this->deputy()->id]);

        $calculator->close($december, $this->deputy());
        $closed = $december->results()->where('user_id', $researcher->id)->first();

        $this->assertSame([35.0, 55.0], [$closed->special_points, $closed->score]);
    }

    public function test_a_new_category_12_score_replaces_the_one_given_and_an_empty_one_takes_it_back(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $calculator = new KpiCalculator();

        $calculator->giveSpecialScore($this->december(), $researcher, 35, $this->deputy());
        $calculator->giveSpecialScore($this->december(), $researcher, 12.5, $this->deputy());

        $this->assertSame(12.5, $this->currentResult($researcher)->special_points);

        $calculator->giveSpecialScore($this->december(), $researcher, null, $this->deputy());

        $this->assertSame(0.0, $this->currentResult($researcher)->special_points);
        $this->assertDatabaseCount('kpi_special_scores', 0);
    }

    /**
     * @return array<string, array{float}>
     */
    public static function specialScoresOutOfRange(): array
    {
        return [
            'below zero' => [-1],
            'above the category maximum' => [50.5],
        ];
    }

    #[DataProvider('specialScoresOutOfRange')]
    public function test_a_category_12_score_must_stay_between_zero_and_fifty(float $points): void
    {
        $this->seed();

        $this->expectException(DomainException::class);

        try {
            (new KpiCalculator())->giveSpecialScore($this->december(), $this->researcher(), $points, $this->deputy());
        } finally {
            $this->assertDatabaseCount('kpi_special_scores', 0);
        }
    }

    public function test_a_category_12_score_is_given_only_to_research_staff_in_an_open_month(): void
    {
        $this->seed();
        $calculator = new KpiCalculator();
        $december = $this->december();

        try {
            $calculator->giveSpecialScore($december, $this->deputy(), 20, $this->deputy());
            $this->fail('A deputy got a category 12 score.');
        } catch (DomainException) {
        }

        $calculator->close($december, $this->deputy());

        try {
            $calculator->giveSpecialScore($december, $this->researcher(), 20, $this->deputy());
            $this->fail('A closed month took a category 12 score.');
        } catch (DomainException) {
        }

        $this->assertDatabaseCount('kpi_special_scores', 0);
    }

    public function test_closing_a_month_records_its_results_and_opens_the_next(): void
    {
        $this->seed();
        $this->travelTo('2026-12-25 10:00');
        $researcher = $this->researcher();
        $counted = $this->task($researcher, ['total' => 20]);
        $late = $this->task($researcher, ['status' => 'Выполняется', 'total' => null, 'overdue' => 1]);
        $calculator = new KpiCalculator();
        $december = $this->december();

        $calculator->close($december, $this->deputy());

        $this->assertTrue($december->isClosed());
        $this->assertSame($this->deputy()->id, $december->closed_by);
        $this->assertSame($december->id, $counted->refresh()->kpi_period_id);
        $this->assertDatabaseHas('kpi_penalties', ['kpi_period_id' => $december->id, 'task_id' => $late->id, 'type' => KpiPenalty::LATE, 'points' => 10]);
        $result = $december->results()->where('user_id', $researcher->id)->first();
        $this->assertSame([1, 20.0, 1, 10, 10.0, 5.0], [$result->done_tasks, $result->points, $result->late_tasks, $result->penalty, $result->score, $result->bonus_percent]);
        $this->assertSame('2027-01-01', $calculator->currentPeriod()->month->toDateString());
        $this->assertSame(0.0, $this->currentResult($researcher)->points);
    }

    public function test_a_closed_month_keeps_its_results_when_a_task_changes(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $task = $this->task($researcher, ['total' => 20]);
        $calculator = new KpiCalculator();
        $december = $this->december();
        $calculator->close($december, $this->deputy());

        $task->update(['total' => 5]);

        $this->assertSame(20.0, $calculator->results($december)->firstWhere('user_id', $researcher->id)->points);
    }

    public function test_a_task_confirmed_after_its_month_closed_counts_in_the_next_month(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $task = $this->task($researcher, ['status' => 'Ждет подтверждения', 'total' => null]);
        $calculator = new KpiCalculator();
        $december = $this->december();
        $calculator->close($december, $this->deputy());

        $task->update(['status' => 'Выполнено', 'total' => 18]);

        $this->assertSame(0.0, $calculator->results($december)->firstWhere('user_id', $researcher->id)->points);
        $this->assertSame(18.0, $this->currentResult($researcher)->points);
    }

    public function test_a_late_task_takes_points_only_once(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $this->task($researcher, ['status' => 'Выполняется', 'total' => null, 'overdue' => 1]);
        (new KpiCalculator())->close($this->december(), $this->deputy());

        $result = $this->currentResult($researcher);

        $this->assertSame(0, $result->late_tasks);
        $this->assertSame(0, $result->penalty);
    }

    public function test_a_month_cannot_be_closed_twice(): void
    {
        $this->seed();
        $calculator = new KpiCalculator();
        $december = $this->december();
        $calculator->close($december, $this->deputy());

        $this->expectExceptionObject(new DomainException(__('kpi.month_already_closed')));

        $calculator->close($december, $this->deputy());
    }

    public function test_a_month_cannot_be_closed_while_an_earlier_one_is_open(): void
    {
        $this->seed();
        $this->travelTo('2027-01-25 10:00');
        $january = KpiPeriod::factory()->create(['month' => '2027-01-01']);

        $this->expectExceptionObject(new DomainException(__('kpi.earlier_month_open')));

        (new KpiCalculator())->close($january, $this->deputy());
    }

    public function test_a_month_cannot_be_closed_before_it_begins(): void
    {
        $this->seed();
        $this->travelTo('2026-12-25 10:00');
        $calculator = new KpiCalculator();
        $calculator->close($this->december(), $this->deputy());

        $this->expectExceptionObject(new DomainException(__('kpi.month_not_started')));

        $calculator->close($calculator->currentPeriod(), $this->deputy());
    }

    public function test_a_deputy_penalizes_a_task_the_month_counts(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $task = $this->task($researcher, ['total' => 20]);

        (new KpiCalculator())->penalize($this->december(), $task, $this->deputy());

        $this->assertDatabaseHas('kpi_penalties', [
            'kpi_period_id' => $this->december()->id,
            'user_id' => $researcher->id,
            'task_id' => $task->id,
            'type' => KpiPenalty::MANUAL,
            'points' => 10,
            'created_by' => $this->deputy()->id,
        ]);
        $result = $this->currentResult($researcher);
        $this->assertSame([20.0, 10, 10.0], [$result->points, $result->penalty, $result->score]);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function tasksTheMonthDoesNotCount(): array
    {
        return [
            'not confirmed' => [['status' => 'Ждет подтверждения', 'total' => null], 3],
            'due next month' => [['deadline' => '2027-01-05'], 3],
            'of someone outside the research staff' => [[], 14],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('tasksTheMonthDoesNotCount')]
    public function test_a_deputy_penalizes_only_tasks_the_month_counts(array $attributes, int $roleId): void
    {
        $this->seed();
        $task = $this->task(User::where('role_id', $roleId)->first(), $attributes);

        $this->expectExceptionObject(new DomainException(__('kpi.task_not_counted')));

        (new KpiCalculator())->penalize($this->december(), $task, $this->deputy());
    }

    public function test_a_task_takes_one_deputy_penalty(): void
    {
        $this->seed();
        $task = $this->task($this->researcher());
        $calculator = new KpiCalculator();
        $calculator->penalize($this->december(), $task, $this->deputy());

        $this->expectExceptionObject(new DomainException(__('kpi.task_already_penalized')));

        $calculator->penalize($this->december(), $task, $this->deputy());
    }

    public function test_a_deputy_penalty_can_be_withdrawn_while_its_month_is_open(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $calculator = new KpiCalculator();
        $penalty = $calculator->penalize($this->december(), $this->task($researcher, ['total' => 20]), $this->deputy());

        $calculator->withdraw($penalty);

        $this->assertModelMissing($penalty);
        $this->assertSame(20.0, $this->currentResult($researcher)->score);
    }

    public function test_a_closed_month_takes_no_more_changes(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $calculator = new KpiCalculator();
        $december = $this->december();
        $penalty = $calculator->penalize($december, $this->task($researcher), $this->deputy());
        $another = $this->task($researcher, ['total' => 15]);
        $calculator->close($december, $this->deputy());

        $this->assertThrows(fn () => $calculator->withdraw($penalty), DomainException::class, __('kpi.month_already_closed'));
        $this->assertThrows(fn () => $calculator->penalize($december, $another, $this->deputy()), DomainException::class, __('kpi.month_already_closed'));
        $this->assertThrows(fn () => $calculator->changeScore($december, $another, 5, $this->deputy()), DomainException::class, __('kpi.month_already_closed'));
        $this->assertModelExists($penalty);
        $this->assertSame(15.0, (float) $another->refresh()->total);
    }

    public function test_a_deputy_changes_the_score_of_a_task_the_month_counts_and_its_history_keeps_it(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $task = $this->task($researcher, ['total' => 10]);

        (new KpiCalculator())->changeScore($this->december(), $task, 7.5, $this->deputy());

        $this->assertSame(7.5, (float) $task->refresh()->total);
        $this->assertSame(7.5, $this->currentResult($researcher)->points);
        $log = TaskLog::where('task_id', $task->id)->sole();
        $this->assertSame(['score_changed', $this->deputy()->id], [$log->action, $log->user_id]);
        app()->setLocale('uz');
        $this->assertSame(__('notifications.log_score_changed').' 10 → 7.5', $log->translatedDescription());
    }

    /**
     * @return array<string, array{float}>
     */
    public static function scoresOutsideTheMaximum(): array
    {
        return [
            'below zero' => [-1],
            'above the maximum of 25' => [25.5],
        ];
    }

    #[DataProvider('scoresOutsideTheMaximum')]
    public function test_a_score_must_stay_between_zero_and_the_task_maximum(float $score): void
    {
        $this->seed();
        $task = $this->task($this->researcher(), ['total' => 10]);

        $this->assertThrows(
            fn () => (new KpiCalculator())->changeScore($this->december(), $task, $score, $this->deputy()),
            DomainException::class,
            __('kpi.score_out_of_range', ['max' => 25]),
        );
        $this->assertSame(10.0, (float) $task->refresh()->total);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('tasksTheMonthDoesNotCount')]
    public function test_a_deputy_changes_scores_only_of_tasks_the_month_counts(array $attributes, int $roleId): void
    {
        $this->seed();
        $task = $this->task(User::where('role_id', $roleId)->first(), $attributes);

        $this->expectExceptionObject(new DomainException(__('kpi.task_not_counted')));

        (new KpiCalculator())->changeScore($this->december(), $task, 5, $this->deputy());
    }

    public function test_the_breakdown_of_an_open_month_lists_what_it_takes_from_the_employee(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $counted = $this->task($researcher, ['deadline' => '2026-12-10', 'total' => 20]);
        $penalized = $this->task($researcher, ['deadline' => '2026-12-15', 'total' => 15]);
        $late = $this->task($researcher, ['status' => 'Выполняется', 'total' => null, 'overdue' => 1]);
        $this->task($researcher, ['deadline' => '2027-01-05']);
        $this->task(User::where('role_id', 4)->first());
        $calculator = new KpiCalculator();
        $penalty = $calculator->penalize($this->december(), $penalized, $this->deputy());

        $breakdown = $calculator->breakdown($this->december(), $researcher);

        $this->assertSame([$counted->id, $penalized->id], $breakdown['counted']->modelKeys());
        $this->assertSame([$late->id], $breakdown['late']->modelKeys());
        $this->assertSame([$penalty->id], $breakdown['penalties']->modelKeys());
    }

    public function test_the_breakdown_of_a_closed_month_lists_what_it_took(): void
    {
        $this->seed();
        $researcher = $this->researcher();
        $counted = $this->task($researcher, ['total' => 20]);
        $late = $this->task($researcher, ['status' => 'Выполняется', 'total' => null, 'overdue' => 1]);
        $calculator = new KpiCalculator();
        $december = $this->december();
        $calculator->close($december, $this->deputy());
        $this->task($researcher, ['total' => 5]);

        $breakdown = $calculator->breakdown($december, $researcher);

        $this->assertSame([$counted->id], $breakdown['counted']->modelKeys());
        $this->assertSame([$late->id], $breakdown['late']->modelKeys());
    }
}
