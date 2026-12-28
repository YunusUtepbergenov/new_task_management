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
 * An employee's page in the KPI month review: everyone who opens the list sees the employee's
 * counted and late tasks and steps to the previous or next employee; only the director and
 * deputies take points for tasks that should not have scored or change scores.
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

    public function test_everyone_who_opens_the_list_opens_an_employee_page(): void
    {
        $this->seed();
        $page = route('kpi.review.employee', $this->researcher());

        foreach ([User::factory()->create(), User::factory()->head()->create(), User::factory()->create(['role_id' => 7]), User::factory()->create(['role_id' => 5]), User::factory()->deputy()->create(), User::factory()->director()->create()] as $user) {
            $this->actingAs($user)->get($page)->assertOk();
        }

        $this->actingAs(User::factory()->mailer()->create())->get($page)->assertForbidden();
    }

    public function test_others_see_the_tasks_without_any_changes(): void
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
        $this->actingAs(User::factory()->create());

        $this->page($this->researcher(), ['month' => '2026-12'])
            ->assertSee([$task->name, $penalized->name, $late->name])
            ->assertDontSeeHtml('wire:click="penalize(')
            ->assertDontSeeHtml('wire:click="withdrawPenalty(')
            ->assertDontSeeHtml('changeScore')
            ->assertDontSeeHtml('giveSpecialScore')
            ->assertDontSeeHtml('wire:click="deleteTask(');
    }

    public function test_only_a_deputy_deletes_a_task_even_one_the_viewer_created(): void
    {
        $this->seed();
        $task = $this->ownTask();
        $this->actingAs($this->researcher());

        $this->page($this->researcher())
            ->call('deleteTask', $task->id)
            ->assertForbidden();

        $this->assertModelExists($task);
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
            ->assertSee([$this->researcher()->name, $counted->name, $late->name])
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

    /**
     * Three leading researchers of the last research sector, named to close the list, the last
     * of them with the best score.
     *
     * @return list<User>
     */
    private function lastThreeOfTheList(): array
    {
        return collect([1 => 100, 2 => 200, 3 => 300])->map(function (int $points, int $number): User {
            $employee = User::factory()->create(['sector_id' => 16, 'role_id' => 4, 'name' => 'Яяя '.$number]);
            $this->ownTask(['total' => $points], $employee);

            return $employee;
        })->values()->all();
    }

    public function test_the_pager_steps_through_the_list_sector_by_sector(): void
    {
        $this->seed();
        [$first, $second, $third] = $this->lastThreeOfTheList();
        $this->actingAs($this->deputy());
        $pageOf = fn (User $employee): string => 'href="'.e(route('kpi.review.employee', ['user' => $employee->id, 'month' => '2026-12'])).'"';
        $total = (new KpiCalculator())->results($this->december())->count();

        $this->page($second)
            ->assertSee(__('kpi.review.position', ['position' => $total - 1, 'total' => $total]))
            ->assertSeeHtml($pageOf($first))
            ->assertSeeHtml($pageOf($third))
            ->assertSeeHtml('href="'.e(route('kpi.review', ['month' => '2026-12'])).'"');

        $this->page($third)
            ->assertSee(__('kpi.review.position', ['position' => $total, 'total' => $total]))
            ->assertDontSeeHtml('x-ref="next"');
    }

    public function test_the_pager_keeps_its_place_after_a_penalty(): void
    {
        $this->seed();
        [$first, $second, $third] = $this->lastThreeOfTheList();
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

    public function test_a_deputy_moves_a_task_to_another_category_for_every_assignee(): void
    {
        $this->seed();
        $task = $this->ownTask(['score_id' => 101, 'total' => 10, 'group_id' => 'group-1']);
        $sameGroup = $this->ownTask(['score_id' => 101, 'total' => 5, 'group_id' => 'group-1'], User::factory()->create());
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->assertSeeHtml('pickCategory($el.dataset)')
            ->call('changeCategory', $task->id, '111')
            ->assertReturned(true)
            ->assertHasNoErrors();

        foreach ([$task, $sameGroup] as $member) {
            $this->assertSame([111, 2], [(int) $member->refresh()->score_id, (int) $member->kpi_category_id]);
            $this->assertDatabaseHas('task_logs', ['task_id' => $member->id, 'user_id' => $this->deputy()->id, 'action' => 'category_changed']);
        }

        $this->assertSame(10.0, (float) $task->total);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedCategories(): array
    {
        return [
            'one whose maximum is below the score' => ['105', 'kpi.score_does_not_fit_category'],
            'one no longer offered' => ['1', 'kpi.category_not_offered'],
        ];
    }

    #[DataProvider('refusedCategories')]
    public function test_a_category_the_task_cannot_take_is_explained(string $category, string $message): void
    {
        $this->seed();
        $task = $this->ownTask(['score_id' => 101, 'total' => 20]);
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->call('changeCategory', $task->id, $category)
            ->assertReturned(false)
            ->assertHasErrors('category')
            ->assertSee(__($message, ['score' => '20', 'max' => 10, 'name' => $this->researcher()->name]));

        $this->assertSame(101, (int) $task->refresh()->score_id);
    }

    public function test_only_deputies_change_a_category(): void
    {
        $this->seed();
        $task = $this->ownTask(['score_id' => 101]);
        $this->actingAs(User::factory()->director()->create());

        $this->page($this->researcher())
            ->assertDontSeeHtml('pickCategory($el.dataset)')
            ->call('changeCategory', $task->id, '111')
            ->assertForbidden();

        $this->assertSame(101, (int) $task->refresh()->score_id);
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

        $page->call('giveSpecialScore', '35', 'Подготовил доклад для Сената')
            ->assertHasNoErrors()
            ->assertReturned(true)
            ->assertSeeHtml("x-data=\"{ value: '35', note: ")
            ->assertSee($this->deputy()->short_name);

        $this->assertDatabaseHas('kpi_special_scores', ['kpi_period_id' => $this->december()->id, 'user_id' => $this->researcher()->id, 'points' => 35, 'note' => 'Подготовил доклад для Сената', 'given_by' => $this->deputy()->id]);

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

    public function test_a_note_needs_a_score_and_a_limited_length(): void
    {
        $this->seed();
        $this->actingAs($this->deputy());

        $this->page($this->researcher())
            ->call('giveSpecialScore', '', 'Подготовил доклад')
            ->assertReturned(false)
            ->assertSee(__('kpi.note_without_score'))
            ->call('giveSpecialScore', '35', str_repeat('я', 501))
            ->assertReturned(false)
            ->assertSee(__('kpi.note_too_long', ['max' => 500]));

        $this->assertDatabaseCount('kpi_special_scores', 0);
    }

    public function test_others_read_the_note_without_a_field(): void
    {
        $this->seed();
        (new KpiCalculator())->giveSpecialScore($this->december(), $this->researcher(), 35, $this->deputy(), 'Подготовил доклад для Сената');
        $this->actingAs(User::factory()->create());

        $this->page($this->researcher())
            ->assertSee('Подготовил доклад для Сената')
            ->assertDontSeeHtml('kp-special-note');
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
