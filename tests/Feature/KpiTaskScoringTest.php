<?php

namespace Tests\Feature;

use App\Livewire\ViewModal;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class KpiTaskScoringTest extends TestCase
{
    use RefreshDatabase;

    /** Methodology category 1, with items 1.1 to 1.10, the highest maximum 25. */
    private const CATEGORY_ID = 1;

    /** Item 1.5 "Прочие доклады", maximum 10. */
    private const OTHER_REPORTS_ITEM = 105;

    /** Methodology category 3, whose only item is 114, maximum 40. */
    private const SINGLE_ITEM_CATEGORY_ID = 3;

    private const SINGLE_ITEM = 114;

    private function sectorHead(): User
    {
        return User::where('role_id', 2)->first();
    }

    /**
     * A task the sector head gave under methodology category 1, submitted and waiting for the
     * head's score.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function submittedTask(User $head, array $attributes = []): Task
    {
        $assignee = User::where('role_id', 3)->first();

        return Task::create($attributes + [
            'creator_id' => $head->id,
            'user_id' => $assignee->id,
            'sector_id' => $assignee->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'kpi_category_id' => self::CATEGORY_ID,
            'name' => 'Докладная записка о ценах',
            'description' => 'Описание',
            'deadline' => '2026-12-20',
            'status' => 'Ждет подтверждения',
            'overdue' => 0,
        ]);
    }

    /**
     * Two members of one group task under methodology category 1, both waiting for the head's
     * score.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: Task, 1: Task}
     */
    private function submittedGroupTask(User $head, array $attributes = []): array
    {
        $attributes['group_id'] = Str::uuid()->toString();

        return [
            $this->submittedTask($head, $attributes),
            $this->submittedTask($head, ['user_id' => User::where('role_id', 4)->first()->id] + $attributes),
        ];
    }

    private function assertNotScored(Task $task): void
    {
        $task->refresh();
        $this->assertSame('Ждет подтверждения', $task->status);
        $this->assertNull($task->total);
    }

    public function test_the_window_shows_the_subcategory_and_scores_within_its_maximum(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        $digest = DB::table('scores')->where('code', '1.6')->value('id');
        $task = $this->submittedTask($head, ['score_id' => $digest]);
        $this->actingAs($head);

        $window = Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->assertSee('1.6. Подготовка дайджеста')
            ->assertDontSee('1. Подготовка информационно-аналитических материалов')
            ->assertSee('Оценка (Макс: 10)');

        $window->set('taskScore', 12)->call('taskConfirmed', $task->id)->assertSet('errorMsg', __('notifications.score_between').' 0 и 10');
        $this->assertNull($task->fresh()->total);

        $window->set('taskScore', 8)->call('taskConfirmed', $task->id)->assertSet('errorMsg', null);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->assertSeeHtml('<span class="vm-meta-value">8/10</span>');
    }

    public function test_the_confirm_window_shows_the_score_limit_without_listing_subcategories(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        $task = $this->submittedTask($head);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->assertSee('Оценка (Макс: 25)')
            ->assertDontSee('Прочие доклады')
            ->assertDontSeeHtml('vm-score-guide');
    }

    public function test_the_head_scores_up_to_the_category_highest_maximum_without_a_subcategory(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        $task = $this->submittedTask($head);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->set('taskScore', 25)
            ->call('taskConfirmed', $task->id)
            ->assertSet('errorMsg', null);

        $task->refresh();
        $this->assertSame('Выполнено', $task->status);
        $this->assertSame(25.0, (float) $task->total);
        $this->assertNull($task->score_id);
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
    }

    public function test_a_score_above_the_category_highest_maximum_is_refused(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        $task = $this->submittedTask($head);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->set('taskScore', 26)
            ->call('taskConfirmed', $task->id)
            ->assertSet('errorMsg', __('notifications.score_between') . ' 0 и 25');

        $this->assertNotScored($task);
    }

    public function test_a_category_with_one_subcategory_gives_it_to_the_task_when_scored(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        $task = $this->submittedTask($head, ['kpi_category_id' => self::SINGLE_ITEM_CATEGORY_ID]);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->set('taskScore', 40)
            ->call('taskConfirmed', $task->id)
            ->assertSet('errorMsg', null);

        $task->refresh();
        $this->assertSame(self::SINGLE_ITEM, $task->score_id);
        $this->assertSame(40.0, (float) $task->total);
    }

    public function test_a_task_that_has_a_subcategory_is_scored_within_its_maximum(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        $task = $this->submittedTask($head, ['score_id' => self::OTHER_REPORTS_ITEM]);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->assertSee('Оценка (Макс: 10)')
            ->assertDontSee(__('tasks.subcategories_hint'))
            ->set('taskScore', 11)
            ->call('taskConfirmed', $task->id)
            ->assertSet('errorMsg', __('notifications.score_between') . ' 0 и 10');

        $this->assertNotScored($task);
        $this->assertSame(self::OTHER_REPORTS_ITEM, $task->score_id);
    }

    public function test_scoring_a_group_task_leaves_every_member_without_a_subcategory(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        [$first, $second] = $this->submittedGroupTask($head);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $first->id)
            ->set('groupScores', [$first->id => 15, $second->id => 10])
            ->call('taskConfirmed', $first->id)
            ->assertSet('errorMsg', null);

        $first->refresh();
        $second->refresh();
        $this->assertSame(['Выполнено', 'Выполнено'], [$first->status, $second->status]);
        $this->assertSame([15.0, 10.0], [(float) $first->total, (float) $second->total]);
        $this->assertSame([null, null], [$first->score_id, $second->score_id]);
    }

    public function test_scoring_a_group_task_keeps_the_sum_within_the_category_highest_maximum(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        [$first, $second] = $this->submittedGroupTask($head);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $first->id)
            ->set('groupScores', [$first->id => 15, $second->id => 15])
            ->call('taskConfirmed', $first->id)
            ->assertSet('errorMsg', __('notifications.sum_exceeds') . ' (30) ' . __('notifications.exceeds_max') . ' (25).');

        $this->assertNotScored($first);
        $this->assertNotScored($second);
    }

    public function test_scoring_a_group_task_in_a_category_with_one_subcategory_gives_it_to_every_member(): void
    {
        $this->seed();
        $head = $this->sectorHead();
        [$first, $second] = $this->submittedGroupTask($head, ['kpi_category_id' => self::SINGLE_ITEM_CATEGORY_ID]);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $first->id)
            ->set('groupScores', [$first->id => 20, $second->id => 20])
            ->call('taskConfirmed', $first->id)
            ->assertSet('errorMsg', null);

        $this->assertSame([self::SINGLE_ITEM, self::SINGLE_ITEM], [$first->refresh()->score_id, $second->refresh()->score_id]);
    }

    public function test_scoring_a_support_staff_task_uses_its_own_category(): void
    {
        $this->seed();
        DB::table('scores')->insert(['id' => 49, 'name' => 'Подбор кадров', 'min_score' => 0, 'max_score' => 15]);
        $head = $this->sectorHead();
        $task = $this->submittedTask($head, ['score_id' => 49]);
        $this->actingAs($head);

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->assertSee('Оценка (Макс: 15)')
            ->set('taskScore', 12)
            ->call('taskConfirmed', $task->id)
            ->assertSet('errorMsg', null);

        $task->refresh();
        $this->assertSame(49, $task->score_id);
        $this->assertNull($task->kpi_category_id);
        $this->assertSame(12.0, (float) $task->total);
    }
}
