<?php

namespace Tests\Feature;

use App\Livewire\EditTaskModal;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Changing a task's deadline in the edit window: a later date extends it past the deadline it was
 * given, an earlier one becomes its deadline, and the history records each real change once.
 */
class TaskDeadlineEditTest extends TestCase
{
    use RefreshDatabase;

    private function sectorHead(): User
    {
        return User::where('role_id', 2)->first();
    }

    /**
     * A task the sector head gave a researcher, due 20 December 2026 unless the attributes say
     * otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function task(array $attributes = []): Task
    {
        $assignee = User::where('role_id', 3)->first();

        return Task::create($attributes + [
            'creator_id' => $this->sectorHead()->id,
            'user_id' => $assignee->id,
            'sector_id' => $assignee->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'score_id' => 101,
            'name' => 'Докладная записка о ценах',
            'description' => 'Описание',
            'deadline' => '2026-12-20',
            'status' => 'Выполняется',
            'overdue' => 0,
        ]);
    }

    private function editWindow(Task $task): Testable
    {
        $this->actingAs($this->sectorHead());

        return Livewire::test(EditTaskModal::class)->call('loadTask', $task->id);
    }

    /**
     * The date the task is due by now: its extension, or else its deadline.
     */
    private function dueDate(Task $task): string
    {
        $task->refresh();

        return Carbon::parse($task->extended_deadline ?? $task->deadline)->toDateString();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();

        // Production stores the tasks the window creates without a description, but the
        // migrations declare the column NOT NULL.
        Schema::table('tasks', function (Blueprint $table): void {
            $table->text('description')->nullable()->change();
        });
    }

    public function test_the_window_opens_with_the_date_the_task_is_due(): void
    {
        $this->editWindow($this->task())->assertSet('deadline', '2026-12-20');
        $this->editWindow($this->task(['extended_deadline' => '2026-12-27']))->assertSet('deadline', '2026-12-27');
    }

    public function test_a_later_date_extends_the_deadline_and_is_recorded(): void
    {
        $task = $this->task();

        $this->editWindow($task)->set('deadline', '2026-12-27')->call('taskUpdate')->assertHasNoErrors();

        $task->refresh();
        $this->assertSame('2026-12-20', $task->deadline);
        $this->assertSame('2026-12-27', $this->dueDate($task));
        $log = TaskLog::where('task_id', $task->id)->where('action', 'deadline_extended')->sole();
        $this->assertSame(__('notifications.log_deadline_extended').' 20.12.2026 → 27.12.2026', $log->translatedDescription());
    }

    public function test_an_earlier_date_becomes_the_deadline_and_is_recorded(): void
    {
        $task = $this->task();

        $this->editWindow($task)->set('deadline', '2026-12-18')->call('taskUpdate')->assertHasNoErrors();

        $this->assertSame('2026-12-18', $this->dueDate($task));
        $this->assertNull($task->fresh()->extended_deadline);
        $log = TaskLog::where('task_id', $task->id)->where('action', 'deadline_changed')->sole();
        $this->assertSame(__('notifications.log_deadline_changed').' 20.12.2026 → 18.12.2026', $log->translatedDescription());
    }

    public function test_an_extension_can_be_shortened_and_taken_back(): void
    {
        $task = $this->task(['extended_deadline' => '2026-12-27']);

        $this->editWindow($task)->set('deadline', '2026-12-23')->call('taskUpdate')->assertHasNoErrors();
        $this->assertSame('2026-12-23', $this->dueDate($task));

        $this->editWindow($task)->set('deadline', '2026-12-20')->call('taskUpdate')->assertHasNoErrors();
        $this->assertSame('2026-12-20', $this->dueDate($task));
        $this->assertNull($task->fresh()->extended_deadline);
    }

    public function test_editing_something_else_keeps_the_deadline_and_records_no_change_of_it(): void
    {
        $task = $this->task(['extended_deadline' => '2026-12-27']);

        $this->editWindow($task)->set('name', 'Докладная записка о ценах на хлопок')->call('taskUpdate')->assertHasNoErrors();

        $this->assertSame('2026-12-27', $this->dueDate($task));
        $this->assertSame('Докладная записка о ценах на хлопок', $task->fresh()->name);
        $this->assertFalse(TaskLog::where('task_id', $task->id)->whereIn('action', ['deadline_extended', 'deadline_changed'])->exists());
    }

    public function test_every_member_of_a_group_task_gets_the_new_deadline(): void
    {
        $groupId = Str::uuid()->toString();
        $first = $this->task(['group_id' => $groupId]);
        $second = $this->task(['group_id' => $groupId, 'user_id' => User::where('role_id', 4)->first()->id]);

        $this->editWindow($first)->set('deadline', '2026-12-18')->call('taskUpdate')->assertHasNoErrors();

        $this->assertSame('2026-12-18', $this->dueDate($first));
        $this->assertSame('2026-12-18', $this->dueDate($second));
    }

    public function test_the_new_deadline_holds_when_the_assignees_change_too(): void
    {
        $task = $this->task();
        $newAssignee = User::where('role_id', 4)->first();

        $this->editWindow($task)
            ->set('userIds', [$newAssignee->id])
            ->set('deadline', '2026-12-18')
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $replacement = Task::where('user_id', $newAssignee->id)->where('name', 'Докладная записка о ценах')->sole();
        $this->assertSame('2026-12-18', $this->dueDate($replacement));
    }
}
