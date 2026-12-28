<?php

namespace Tests\Feature;

use App\Exports\Sheets\ReportsPerMonthSheet;
use App\Exports\UserExport;
use App\Livewire\Reports\Kpi;
use App\Livewire\Reports\User as UserReport;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A 2026 methodology task the head scored has no subcategory until one is assigned, so its
 * score is limited by and shown against its category's highest maximum, 25 for category 1.
 */
class KpiScoreWithoutSubcategoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A December 2026 task of methodology category 1 that the head scored 25.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function scoredTask(array $attributes = []): Task
    {
        $assignee = User::where('role_id', 3)->first();

        return Task::create($attributes + [
            'creator_id' => User::where('role_id', 2)->first()->id,
            'user_id' => $assignee->id,
            'sector_id' => $assignee->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'kpi_category_id' => 1,
            'name' => 'Докладная записка о ценах',
            'description' => 'Описание',
            'deadline' => '2026-12-20',
            'status' => 'Выполнено',
            'overdue' => 0,
            'total' => 25,
        ]);
    }

    private function deputy(): User
    {
        return User::where('role_id', 14)->first();
    }

    public function test_the_score_counts_in_the_user_kpi(): void
    {
        $this->seed();
        $task = $this->scoredTask();

        $this->assertEquals(['kpi' => 25, 'ovr_kpi' => 25], $task->user->kpiBoth('2026-12-01', '2026-12-31'));
    }

    public function test_the_score_counts_in_the_kpi_report(): void
    {
        $this->seed();
        $task = $this->scoredTask();
        $this->actingAs($this->deputy());

        Livewire::withoutLazyLoading()
            ->test(Kpi::class)
            ->set('selectedMonth', '2026-12')
            ->assertViewHas('users', fn ($users): bool => $users->firstWhere('id', $task->user_id)->kpi_score == 25);
    }

    public function test_the_user_report_shows_the_score_against_the_category_maximum(): void
    {
        $this->seed();
        $task = $this->scoredTask();
        $this->actingAs($task->creator);

        Livewire::test(UserReport::class, ['userId' => $task->user_id, 'start' => '2026-12-01', 'end' => '2026-12-31'])
            ->assertSee('25/25');
    }

    public function test_a_deputy_changes_the_score_up_to_the_category_maximum(): void
    {
        $this->seed();
        $task = $this->scoredTask(['total' => 10]);
        $this->actingAs($this->deputy());

        Livewire::test(UserReport::class, ['userId' => $task->user_id, 'start' => '2026-12-01', 'end' => '2026-12-31'])
            ->set("editedScores.{$task->id}", 25)
            ->call('saveScore', $task->id)
            ->assertHasNoErrors();

        $this->assertSame(25.0, (float) $task->refresh()->total);
    }

    public function test_only_a_deputy_changes_the_score(): void
    {
        $this->seed();
        $task = $this->scoredTask(['total' => 10]);
        $this->actingAs($task->user);

        Livewire::test(UserReport::class, ['userId' => $task->user_id, 'start' => '2026-12-01', 'end' => '2026-12-31'])
            ->set("editedScores.{$task->id}", 25)
            ->call('saveScore', $task->id)
            ->assertForbidden();

        $this->assertSame(10.0, (float) $task->refresh()->total);
    }

    public function test_a_deputy_cannot_raise_the_score_above_the_category_maximum(): void
    {
        $this->seed();
        $task = $this->scoredTask(['total' => 10]);
        $this->actingAs($this->deputy());

        Livewire::test(UserReport::class, ['userId' => $task->user_id, 'start' => '2026-12-01', 'end' => '2026-12-31'])
            ->set("editedScores.{$task->id}", 26)
            ->call('saveScore', $task->id)
            ->assertHasErrors("editedScores.{$task->id}");

        $this->assertSame(10.0, (float) $task->refresh()->total);
    }

    public function test_the_kpi_export_shows_the_score_against_the_category_maximum(): void
    {
        $this->seed();
        $this->scoredTask();

        $html = (new UserExport('2026-12-01', '2026-12-31'))->view()->render();

        $this->assertStringContainsString('25/25', $html);
    }

    public function test_the_sector_export_shows_the_score_against_the_category_maximum(): void
    {
        $this->seed();
        // The sheet lists only the tasks of the current month.
        $task = $this->scoredTask(['deadline' => now()->toDateString()]);

        $html = (new ReportsPerMonthSheet($task->sector_id, now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()))
            ->view()
            ->render();

        $this->assertStringContainsString('25/25', $html);
    }
}
