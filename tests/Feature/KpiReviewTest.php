<?php

namespace Tests\Feature;

use App\Livewire\Reports\KpiReview;
use App\Models\KpiPenalty;
use App\Models\KpiPeriod;
use App\Models\Task;
use App\Models\User;
use App\Services\KpiCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The research staff's KPI month as one list: every employee's result. The director and deputies
 * open each employee's page and close the month; HR, the accountants and the research staff see
 * the list and download what their role allows.
 */
class KpiReviewTest extends TestCase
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
     * A task of the employee due in December 2026, confirmed with 20 points unless the
     * attributes say otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function taskFor(User $user, array $attributes = []): Task
    {
        return Task::create($attributes + [
            'creator_id' => $this->deputy()->id,
            'user_id' => $user->id,
            'sector_id' => $user->sector_id,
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

    private function hr(): User
    {
        return User::factory()->create(['role_id' => 7]);
    }

    public function test_the_research_staff_hr_accountants_and_managers_open_the_list(): void
    {
        $this->seed();

        foreach ([User::factory()->create(), User::factory()->head()->create(), $this->hr(), User::factory()->create(['role_id' => 5]), User::factory()->deputy()->create(), User::factory()->director()->create()] as $user) {
            $this->actingAs($user)->get(route('kpi.review'))->assertOk();
        }

        $this->actingAs(User::factory()->mailer()->create())->get(route('kpi.review'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role_id' => 8]))->get(route('kpi.review'))->assertForbidden();
    }

    public function test_others_see_the_list_and_employee_pages_without_changes(): void
    {
        $this->seed();
        $this->travelTo('2026-12-25 10:00');
        $this->actingAs($this->hr());

        Livewire::test(KpiReview::class)
            ->assertSee($this->researcher()->name)
            ->assertSeeHtml('href="'.route('kpi.review.employee', ['user' => $this->researcher()->id, 'month' => '2026-12']).'"')
            ->assertDontSee(__('kpi.review.close'))
            ->assertSeeHtml('href="'.route('kpi.export.results', '2026-12').'"')
            ->assertSeeHtml('href="'.route('kpi.export.tasks', '2026-12').'"')
            ->call('closeMonth')
            ->assertForbidden();

        $this->assertFalse($this->december()->isClosed());
    }

    public function test_the_research_staff_are_offered_only_their_sector_tasks(): void
    {
        $this->seed();
        $this->actingAs($this->researcher());

        Livewire::test(KpiReview::class)
            ->assertSee(__('kpi.review.export_sector_tasks'))
            ->assertSeeHtml('href="'.route('kpi.export.tasks', '2026-12').'"')
            ->assertDontSeeHtml('href="'.route('kpi.export.results', '2026-12').'"');
    }

    public function test_the_review_opens_on_the_month_being_scored_and_links_each_employee_page(): void
    {
        $this->seed();
        $this->actingAs($this->deputy());

        Livewire::test(KpiReview::class)
            ->assertSet('month', '2026-12')
            ->assertSee($this->researcher()->name)
            ->assertSeeHtml('href="'.route('kpi.review.employee', ['user' => $this->researcher()->id, 'month' => '2026-12']).'"');
    }

    public function test_the_journal_editors_are_listed_with_the_senior_editor_first_and_open_the_list(): void
    {
        $this->seed();
        $webEditor = User::factory()->create(['sector_id' => 11, 'role_id' => 15, 'name' => 'Ааа']);
        $seniorEditor = User::factory()->create(['sector_id' => 11, 'role_id' => 18, 'name' => 'Яяя']);
        $this->actingAs($webEditor);

        $this->get(route('kpi.review'))->assertOk();
        Livewire::test(KpiReview::class)->assertViewHas('sectors', fn ($sectors): bool => $sectors->collapse()->pluck('user_id')
            ->intersect([$webEditor->id, $seniorEditor->id])->values()->all() === [$seniorEditor->id, $webEditor->id]);
    }

    public function test_the_list_goes_sector_by_sector_under_its_name_with_the_head_first(): void
    {
        $this->seed();
        $employee = User::factory()->create(['sector_id' => 16, 'role_id' => 4, 'name' => 'Ааа']);
        $head = User::factory()->head()->create(['sector_id' => 16, 'name' => 'Яяя']);
        $earlierSector = User::factory()->create(['sector_id' => 15, 'role_id' => 4, 'name' => 'Яяя']);
        $this->taskFor($employee);
        $this->actingAs($this->deputy());

        Livewire::test(KpiReview::class)->assertViewHas('sectors', fn ($sectors): bool => $sectors->collapse()->pluck('user_id')
            ->intersect([$employee->id, $head->id, $earlierSector->id])->values()->all() === [$earlierSector->id, $head->id, $employee->id])
            ->assertSeeInOrder([$earlierSector->sector->name, $head->sector->name]);
    }

    public function test_the_list_by_score_puts_the_highest_first_without_sector_headings(): void
    {
        $this->seed();
        $lower = User::factory()->create(['sector_id' => 2, 'name' => 'Ааа']);
        $higher = User::factory()->create(['sector_id' => 16, 'name' => 'Яяя']);
        (new KpiCalculator())->giveSpecialScore($this->december(), $lower, 40, $this->deputy());
        (new KpiCalculator())->giveSpecialScore($this->december(), $higher, 50, $this->deputy());
        $this->actingAs($this->deputy());

        Livewire::test(KpiReview::class)
            ->assertSeeHtml('kp-sector-row')
            ->set('sort', 'score')
            ->assertDontSeeHtml('kp-sector-row')
            ->assertSeeInOrder([$higher->name, $higher->sector->name, $lower->name])
            ->assertSeeHtml(e(route('kpi.review.employee', ['user' => $higher->id, 'month' => '2026-12', 'sort' => 'score'])))
            ->assertSeeHtml(e(route('kpi.export.results', ['month' => '2026-12', 'sort' => 'score'])));
    }

    public function test_an_unknown_month_shows_the_month_being_scored(): void
    {
        $this->seed();
        $this->actingAs($this->deputy());

        Livewire::withQueryParams(['month' => '2030-01'])
            ->test(KpiReview::class)
            ->assertSet('month', '2026-12');
    }

    public function test_the_month_switcher_steps_through_the_months(): void
    {
        $this->seed();
        KpiPeriod::factory()->create(['month' => '2027-01-01']);
        $this->actingAs($this->deputy());

        Livewire::test(KpiReview::class)
            ->assertSeeHtml("\$set('month', '2027-01')")
            ->assertDontSeeHtml("\$set('month', '2026-11')")
            ->set('month', '2027-01')
            ->assertSeeHtml("\$set('month', '2026-12')")
            ->assertDontSeeHtml("\$set('month', '2027-02')");
    }

    public function test_the_list_adds_the_special_assignments_score_to_the_total(): void
    {
        $this->seed();
        $special = User::factory()->create(['name' => 'Каримов Азиз']);
        (new KpiCalculator())->giveSpecialScore($this->december(), $special, 30, $this->deputy());
        $this->actingAs($this->deputy());

        Livewire::test(KpiReview::class)
            ->assertSee(__('kpi.review.close_special', ['given' => 1, 'total' => (new KpiCalculator())->results($this->december())->count()]))
            ->assertSee($special->name)
            ->assertSeeHtmlInOrder([$special->name, 'kp-col-special', '>30</td>', 'kp-col-score', '>30</td>', 'kp-col-bonus', '></td>'])
            ->assertDontSeeHtml('>15&nbsp;%</td>');

        config(['kpi.show_bonus' => true]);

        Livewire::test(KpiReview::class)->assertSeeHtml('>15&nbsp;%</td>');
    }

    public function test_a_deputy_closes_the_month(): void
    {
        $this->seed();
        $this->travelTo('2026-12-25 10:00');
        $this->taskFor($this->researcher());
        $this->actingAs($this->deputy());

        Livewire::test(KpiReview::class)
            ->assertSee(__('kpi.review.close'))
            ->call('closeMonth')
            ->assertHasNoErrors()
            ->assertDispatched('success')
            ->assertDontSee(__('kpi.review.close'));

        $this->assertSame($this->deputy()->id, $this->december()->closed_by);
    }

    public function test_closing_a_month_someone_already_closed_says_so(): void
    {
        $this->seed();
        $this->actingAs($this->deputy());
        $review = Livewire::test(KpiReview::class);
        (new KpiCalculator())->close($this->december(), User::factory()->deputy()->create());

        $review->call('closeMonth')
            ->assertHasErrors('closing')
            ->assertSee(__('kpi.month_already_closed'));
    }

    public function test_a_closed_month_offers_no_closing(): void
    {
        $this->seed();
        (new KpiCalculator())->close($this->december(), $this->deputy());
        $this->actingAs($this->deputy());

        Livewire::withQueryParams(['month' => '2026-12'])
            ->test(KpiReview::class)
            ->assertSee($this->researcher()->name)
            ->assertDontSee(__('kpi.review.close'));
    }

    public function test_closing_checks_the_role_again(): void
    {
        $this->seed();
        $this->actingAs($this->deputy());
        $review = Livewire::test(KpiReview::class);
        $this->actingAs($this->researcher());

        $review->call('closeMonth')->assertForbidden();

        $this->assertFalse($this->december()->isClosed());
    }
}
