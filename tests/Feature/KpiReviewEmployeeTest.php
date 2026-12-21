<?php

namespace Tests\Feature;

use App\Livewire\Reports\KpiReviewEmployee;
use App\Models\KpiPenalty;
use App\Models\KpiPeriod;
use App\Models\Task;
use App\Models\User;
use App\Services\KpiCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An employee's page in the KPI month review: the director and deputies go through the
 * employee's counted and late tasks, take points for tasks that should not have scored, and
 * step to the previous or next employee of the list.
 */
class KpiReviewEmployeeTest extends TestCase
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

    private function december(): KpiPeriod
    {
        return KpiPeriod::where('month', '2026-12-01')->firstOrFail();
    }

    /**
     * A task the employee created for themselves, due in December 2026 and confirmed with 20
     * points unless the attributes say otherwise. The employee is the seeded researcher unless
     * another is given.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function ownTask(array $attributes = [], ?User $employee = null): Task
    {
        $employee ??= $this->researcher();

        return Task::create($attributes + [
            'creator_id' => $employee->id,
            'user_id' => $employee->id,
            'sector_id' => $employee->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'kpi_category_id' => 1,
            'name' => 'Аналитическая записка о ценах на хлопок',
            'description' => 'Описание',
            'deadline' => '2026-12-15',
            'status' => 'Выполнено',
            'overdue' => 0,
            'total' => 20,
        ]);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function page(User $employee, array $query = []): Testable
    {
        return Livewire::withQueryParams($query)->test(KpiReviewEmployee::class, ['user' => $employee]);
    }

    public function test_only_the_director_and_deputies_open_an_employee_page(): void
    {
        $this->seed();
        $page = route('kpi.review.employee', $this->researcher());

        $this->actingAs(User::factory()->create())->get($page)->assertForbidden();
        $this->actingAs(User::factory()->head()->create())->get($page)->assertForbidden();
        $this->actingAs(User::factory()->deputy()->create())->get($page)->assertOk();
        $this->actingAs(User::factory()->director()->create())->get($page)->assertOk();
    }

    public function test_only_the_research_staff_have_a_page(): void
    {
        $this->seed();

        $this->actingAs(User::factory()->deputy()->create())
            ->get(route('kpi.review.employee', $this->deputy()))
            ->assertNotFound();
    }

    public function test_the_page_shows_the_employee_counted_and_late_tasks(): void
    {
        $this->seed();
        $counted = $this->ownTask();
        $late = $this->ownTask(['name' => 'Доклад о внешней торговле', 'status' => 'Выполняется', 'overdue' => 1, 'total' => null]);
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->assertSee([$this->researcher()->name, $counted->name, __('kpi.review.own_task'), $late->name])
            ->assertSeeHtml('href="'.route('kpi.review', ['month' => '2026-12']).'"');
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function completions(): array
    {
        return [
            'done after its deadline' => [1, true],
            'done in time' => [0, false],
        ];
    }

    #[DataProvider('completions')]
    public function test_a_task_done_late_is_flagged(int $overdue, bool $flagged): void
    {
        $this->seed();
        $this->ownTask(['overdue' => $overdue]);
        $this->actingAs($this->deputy());

        $page = $this->page($this->researcher());

        $flagged
            ? $page->assertSee(__('kpi.review.done_late'))
            : $page->assertDontSee(__('kpi.review.done_late'));
    }

    public function test_the_pager_steps_through_the_list_best_score_first(): void
    {
        $this->seed();
        [$first, $second, $third] = collect([300, 200, 100])->map(function (int $points): User {
            $employee = User::factory()->create();
            $this->ownTask(['total' => $points], $employee);

            return $employee;
        })->all();
        $this->actingAs($this->deputy());
        $pageOf = fn (User $employee): string => 'href="'.e(route('kpi.review.employee', ['user' => $employee->id, 'month' => '2026-12'])).'"';
        $total = (new KpiCalculator())->results($this->december())->count();

        $this->page($second)
            ->assertSee(__('kpi.review.position', ['position' => 2, 'total' => $total]))
            ->assertSeeHtml($pageOf($first))
            ->assertSeeHtml($pageOf($third))
            ->assertSeeHtml('href="'.e(route('kpi.review', ['month' => '2026-12'])).'"');

        $this->page($first)
            ->assertSee(__('kpi.review.position', ['position' => 1, 'total' => $total]))
            ->assertDontSeeHtml('x-ref="previous"');
    }

    public function test_the_pager_keeps_its_place_when_a_penalty_moves_the_employee_down(): void
    {
        $this->seed();
        [$first, $second, $third] = collect([30, 20, 15])->map(function (int $points): User {
            $employee = User::factory()->create();
            $this->ownTask(['total' => $points], $employee);

            return $employee;
        })->all();
        $this->actingAs($this->deputy());
        $pageOf = fn (User $employee): string => 'href="'.route('kpi.review.employee', ['user' => $employee->id, 'month' => '2026-12']).'"';

        $this->page($second)
            ->call('penalize', $second->tasks()->sole()->id)
            ->assertHasNoErrors()
            ->assertSeeHtml($pageOf($first))
            ->assertSeeHtml($pageOf($third));
    }

    public function test_a_deputy_penalizes_a_task_and_withdraws_the_penalty(): void
    {
        $this->seed();
        $task = $this->ownTask();
        $this->actingAs($this->deputy());

        $page = $this->page($this->researcher())
            ->call('penalize', $task->id)
            ->assertHasNoErrors();

        $penalty = KpiPenalty::where('task_id', $task->id)->sole();
        $this->assertSame([10, $this->deputy()->id], [$penalty->points, $penalty->created_by]);
        $page->assertSeeHtml('wire:click="withdrawPenalty('.$penalty->id.')"');

        $page->call('withdrawPenalty', $penalty->id)
            ->assertDontSeeHtml('wire:click="withdrawPenalty(');

        $this->assertModelMissing($penalty);
    }

    public function test_a_penalty_the_month_refuses_is_explained(): void
    {
        $this->seed();
        $task = $this->ownTask(['status' => 'Ждет подтверждения', 'total' => null]);
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->call('penalize', $task->id)
            ->assertHasErrors('review')
            ->assertSee(__('kpi.task_not_counted'));

        $this->assertDatabaseCount('kpi_penalties', 0);
    }

    public function test_a_deputy_changes_a_task_score(): void
    {
        $this->seed();
        $task = $this->ownTask(['total' => 20]);
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->call('changeScore', $task->id, '12.5')
            ->assertReturned(true)
            ->assertHasNoErrors()
            ->assertSeeHtml('data-score="12.5"');

        $this->assertSame(12.5, (float) $task->refresh()->total);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wrongScores(): array
    {
        return [
            'not a number' => ['двенадцать'],
            'above the maximum of 25' => ['30'],
        ];
    }

    #[DataProvider('wrongScores')]
    public function test_a_wrong_score_is_explained_and_kept_out(string $score): void
    {
        $this->seed();
        $task = $this->ownTask(['total' => 20]);
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->call('changeScore', $task->id, $score)
            ->assertReturned(false)
            ->assertHasErrors('score.'.$task->id)
            ->assertSee(__('kpi.score_out_of_range', ['max' => 25]));

        $this->assertSame(20.0, (float) $task->refresh()->total);
    }

    public function test_a_deputy_deletes_a_task_from_the_page(): void
    {
        $this->seed();
        $task = $this->ownTask();
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->assertSeeHtml('wire:click="deleteTask('.$task->id.')"')
            ->call('deleteTask', $task->id)
            ->assertDontSee($task->name);

        $this->assertModelMissing($task);
    }

    public function test_only_deputies_are_offered_deleting_a_task(): void
    {
        $this->seed();
        $this->ownTask();
        $this->actingAs(User::factory()->director()->create());

        $this->page($this->researcher())
            ->assertSeeHtml('wire:click="penalize(')
            ->assertDontSeeHtml('wire:click="deleteTask(');
    }

    public function test_a_deputy_gives_the_category_12_score_and_takes_it_back(): void
    {
        $this->seed();
        $this->ownTask();
        $this->actingAs($this->deputy());
        $page = $this->page($this->researcher());

        $page->call('giveSpecialScore', '35')
            ->assertHasNoErrors()
            ->assertReturned(true)
            ->assertSeeHtml('<span class="kp-sum-value">35</span>')
            ->assertSee($this->deputy()->short_name);

        $this->assertDatabaseHas('kpi_special_scores', ['kpi_period_id' => $this->december()->id, 'user_id' => $this->researcher()->id, 'points' => 35, 'given_by' => $this->deputy()->id]);

        $page->call('giveSpecialScore', '')->assertReturned(true);

        $this->assertDatabaseCount('kpi_special_scores', 0);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wrongSpecialScores(): array
    {
        return [
            'above the category maximum' => ['60'],
            'not a number' => ['много'],
        ];
    }

    #[DataProvider('wrongSpecialScores')]
    public function test_a_wrong_category_12_score_is_explained_and_kept_out(string $points): void
    {
        $this->seed();
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->call('giveSpecialScore', $points)
            ->assertReturned(false)
            ->assertHasErrors('special')
            ->assertSee(__('kpi.score_out_of_range', ['max' => 50]));

        $this->assertDatabaseCount('kpi_special_scores', 0);
    }

    public function test_giving_the_category_12_score_checks_the_role_again(): void
    {
        $this->seed();
        $this->actingAs($this->deputy());
        $page = $this->page($this->researcher());
        $this->actingAs($this->researcher());

        $page->call('giveSpecialScore', '35')->assertForbidden();

        $this->assertDatabaseCount('kpi_special_scores', 0);
    }

    public function test_a_closed_month_offers_no_changes(): void
    {
        $this->seed();
        $task = $this->ownTask();
        $penalized = $this->ownTask(['name' => 'Доклад о внешней торговле']);
        $late = $this->ownTask(['name' => 'Обзор цен на зерно', 'status' => 'Выполняется', 'overdue' => 1, 'total' => null]);
        KpiPenalty::factory()->create([
            'kpi_period_id' => $this->december()->id,
            'user_id' => $penalized->user_id,
            'task_id' => $penalized->id,
            'created_by' => $this->deputy()->id,
        ]);
        (new KpiCalculator())->close($this->december(), $this->deputy());
        $this->actingAs($this->deputy());

        $this->page($this->researcher(), ['month' => '2026-12'])
            ->assertSee([$task->name, $penalized->name, $late->name])
            ->assertDontSeeHtml('wire:click="penalize(')
            ->assertDontSeeHtml('wire:click="withdrawPenalty(')
            ->assertDontSeeHtml('changeScore')
            ->assertDontSeeHtml('giveSpecialScore')
            ->assertDontSeeHtml('wire:click="deleteTask(');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function changes(): array
    {
        return [
            'penalize a task' => ['penalize'],
            'withdraw a penalty' => ['withdrawPenalty'],
            'change a score' => ['changeScore'],
        ];
    }

    #[DataProvider('changes')]
    public function test_the_page_changes_only_the_employee_own_tasks(string $action): void
    {
        $this->seed();
        $colleague = User::factory()->create();
        $task = $this->ownTask([], $colleague);
        $penalty = KpiPenalty::factory()->create([
            'kpi_period_id' => $this->december()->id,
            'user_id' => $colleague->id,
            'task_id' => $this->ownTask(['name' => 'Доклад о внешней торговле'], $colleague)->id,
            'created_by' => $this->deputy()->id,
        ]);
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->call($action, ...['penalize' => [$task->id], 'withdrawPenalty' => [$penalty->id], 'changeScore' => [$task->id, 5]][$action])
            ->assertNotFound();

        $this->assertSame([$penalty->id], KpiPenalty::pluck('id')->all());
        $this->assertSame(20.0, (float) $task->refresh()->total);
    }

    #[DataProvider('changes')]
    public function test_every_change_checks_the_role_again(string $action): void
    {
        $this->seed();
        $task = $this->ownTask();
        $penalty = KpiPenalty::factory()->create([
            'kpi_period_id' => $this->december()->id,
            'user_id' => $task->user_id,
            'created_by' => $this->deputy()->id,
        ]);
        $this->actingAs($this->deputy());
        $page = $this->page($this->researcher());
        $this->actingAs($this->researcher());

        $page->call($action, ...['penalize' => [$task->id], 'withdrawPenalty' => [$penalty->id], 'changeScore' => [$task->id, 5]][$action])
            ->assertForbidden();

        $this->assertDatabaseCount('kpi_penalties', 1);
        $this->assertSame(20.0, (float) $task->refresh()->total);
    }
}
