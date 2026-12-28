<?php

namespace Tests\Feature;

use App\Livewire\EditTaskModal;
use App\Livewire\ViewModal;
use App\Models\Comment;
use App\Models\File;
use App\Models\Repeat;
use App\Models\Response;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The task window and the edit window check on the server who may act on a task, not only by
 * which buttons they show: only who evaluates the task confirms or rejects it, only its assignee
 * submits or takes back the work, only a comment's author deletes it, and only the creator or a
 * deputy edits the task.
 */
class TaskActionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function sectorHead(): User
    {
        return User::where('role_id', 2)->first();
    }

    private function assignee(): User
    {
        return User::where('role_id', 3)->first();
    }

    private function colleague(): User
    {
        return User::where('role_id', 4)->first();
    }

    /**
     * A task the sector head gave the researcher, submitted and waiting for the head's score
     * unless the attributes say otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function submittedTask(array $attributes = []): Task
    {
        $task = Task::create($attributes + [
            'creator_id' => $this->sectorHead()->id,
            'user_id' => $this->assignee()->id,
            'sector_id' => $this->assignee()->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'score_id' => 101,
            'name' => 'Докладная записка о ценах',
            'description' => 'Описание',
            'deadline' => now()->addWeek()->toDateString(),
            'status' => 'Ждет подтверждения',
            'overdue' => 0,
        ]);

        if ($task->status === 'Ждет подтверждения') {
            Response::create(['task_id' => $task->id, 'user_id' => $task->user_id, 'description' => 'Готово']);
        }

        return $task;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function evaluations(): array
    {
        return [
            'confirming' => ['taskConfirmed'],
            'rejecting' => ['taskRejected'],
        ];
    }

    #[DataProvider('evaluations')]
    public function test_only_who_evaluates_the_task_confirms_or_rejects_it(string $action): void
    {
        $this->seed();
        $task = $this->submittedTask();

        foreach ([$this->assignee(), $this->colleague()] as $user) {
            $this->actingAs($user);

            Livewire::test(ViewModal::class)
                ->set('taskScore', 20)
                ->call($action, $task->id)
                ->assertForbidden();
        }

        $task->refresh();
        $this->assertSame('Ждет подтверждения', $task->status);
        $this->assertNull($task->total);
        $this->assertNotNull($task->response);
    }

    public function test_a_task_not_submitted_is_not_confirmed(): void
    {
        $this->seed();
        $task = $this->submittedTask(['status' => 'Выполняется']);
        $this->actingAs($this->sectorHead());

        Livewire::test(ViewModal::class)
            ->set('taskScore', 20)
            ->call('taskConfirmed', $task->id)
            ->assertForbidden();

        $this->assertSame('Выполняется', $task->fresh()->status);
    }

    public function test_the_head_who_gave_the_task_still_confirms_it(): void
    {
        $this->seed();
        $task = $this->submittedTask();
        $this->actingAs($this->sectorHead());

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->set('taskScore', 20)
            ->call('taskConfirmed', $task->id)
            ->assertHasNoErrors();

        $this->assertSame('Выполнено', $task->fresh()->status);
    }

    public function test_only_the_assignee_submits_the_work(): void
    {
        $this->seed();
        $task = $this->submittedTask(['status' => 'Выполняется']);
        $this->actingAs($this->colleague());

        Livewire::test(ViewModal::class)
            ->call('taskClicked', $task->id)
            ->set('description', 'Сдаю за коллегу')
            ->call('storeResponse')
            ->assertForbidden();

        $this->assertNull($task->fresh()->response);
        $this->assertSame('Выполняется', $task->fresh()->status);
    }

    public function test_only_the_assignee_takes_the_submission_back(): void
    {
        $this->seed();
        $task = $this->submittedTask();
        $this->actingAs($this->colleague());

        Livewire::test(ViewModal::class)
            ->call('reSubmit', $task->id)
            ->assertForbidden();

        $this->assertNotNull($task->fresh()->response);
        $this->assertSame('Ждет подтверждения', $task->fresh()->status);
    }

    public function test_only_its_author_deletes_a_comment(): void
    {
        $this->seed();
        $task = $this->submittedTask();
        $comment = Comment::create(['task_id' => $task->id, 'user_id' => $this->assignee()->id, 'comment' => 'Готово, проверьте']);
        $this->actingAs($this->colleague());

        Livewire::test(ViewModal::class)
            ->call('deleteComment', $comment->id)
            ->assertForbidden();

        $this->assertModelExists($comment);
    }

    public function test_only_the_creator_or_a_deputy_edits_a_task(): void
    {
        $this->seed();
        $task = $this->submittedTask(['status' => 'Выполняется']);
        $this->actingAs(User::factory()->head()->create());

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->set('name', 'Записка, исправленная чужим')
            ->call('taskUpdate')
            ->assertForbidden();

        $this->put(route('task.update'), [
            'id' => $task->id,
            'name' => 'Записка, исправленная чужим',
            'user_ids' => [$task->user_id],
            'score_id' => 101,
            'deadline' => $task->deadline,
        ])->assertForbidden();

        $this->assertSame('Докладная записка о ценах', $task->fresh()->name);

        $this->actingAs(User::where('role_id', 14)->first());

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->set('name', 'Записка, исправленная заместителем')
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $this->assertSame('Записка, исправленная заместителем', $task->fresh()->name);
    }

    /**
     * Tasks are deleted, detached from their repeat and moved between statuses only in the task
     * windows, which check the user. The old URLs for it checked nobody and are gone.
     */
    public function test_no_url_deletes_a_task(): void
    {
        $this->seed();
        $task = $this->submittedTask(['group_id' => 'group-1']);
        $sameGroup = $this->submittedTask(['group_id' => 'group-1']);
        $file = File::create(['task_id' => $task->id, 'name' => 'zapiska.docx']);
        $this->actingAs($this->colleague());

        $this->delete("/task/{$task->id}")->assertNotFound();

        $this->assertModelExists($task);
        $this->assertModelExists($sameGroup);
        $this->assertModelExists($file);
        $this->assertNotNull($task->fresh()->response);
    }

    public function test_no_url_deletes_the_repeat_of_a_task(): void
    {
        $this->seed();
        $task = $this->submittedTask();
        $repeat = Repeat::create(['task_id' => $task->id, 'repeat' => 'monthly', 'day' => 5, 'deadline' => $task->deadline]);
        $task->update(['repeat_id' => $repeat->id]);
        $this->actingAs($this->colleague());

        $this->delete("/task/repeat/destroy/{$repeat->id}")->assertNotFound();

        $this->assertModelExists($repeat);
        $this->assertSame($repeat->id, (int) $task->fresh()->repeat_id);
    }

    #[DataProvider('requestedStatuses')]
    public function test_no_url_changes_the_status_of_a_scored_task(string $status): void
    {
        $this->seed();
        $task = $this->submittedTask(['status' => 'Выполнено', 'total' => 20]);
        $this->actingAs($this->colleague());

        $this->put("/task/change/status/{$task->id}", ['status' => $status])->assertNotFound();

        $this->assertSame('Выполнено', $task->fresh()->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requestedStatuses(): array
    {
        return [
            'in progress' => ['Started'],
            'submitted' => ['Submitted'],
        ];
    }
}
