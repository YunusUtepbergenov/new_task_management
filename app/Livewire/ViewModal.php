<?php

namespace App\Livewire;

use App\Events\CommentStoredEvent;
use App\Events\TaskConfirmedEvent;
use App\Events\TaskRejectedEvent;
use App\Events\TaskSubmittedEvent;
use App\Models\Comment;
use App\Models\Response;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

class ViewModal extends Component
{
    use WithFileUploads;

    public ?int $taskId = null;
    public $comment, $comments, $profile;
    public $description, $upload;
    public $phone, $internal;
    public $oldPassword, $newPassword, $confirmPassword;
    public $errorMsg, $taskScore, $coTasks;
    public $groupScores = [];
    public $logs = [];

    private const TASK_EAGER_LOAD = ['user', 'comments', 'files', 'score', 'kpiCategory', 'logs'];

    #[Computed]
    public function task(): ?Task
    {
        if (!$this->taskId) {
            return null;
        }

        return Task::with(self::TASK_EAGER_LOAD)->find($this->taskId);
    }

    public function mount(): void
    {
        $this->errorMsg = null;
        $this->phone = auth()->user()->phone;
        $this->internal = auth()->user()->internal;
    }

    #[On('task-updated')]
    public function onTaskUpdated(): void
    {
        $this->taskId = null;
        $this->coTasks = [];
        $this->logs = [];
    }

    #[On('taskClicked')]
    public function taskClicked($id): void
    {
        $this->reset(['errorMsg', 'taskScore', 'groupScores', 'upload', 'description', 'comment']);
        $this->dispatch('show-modal');

        $clicked = Task::find($id);
        if ($clicked && $clicked->group_id && $clicked->user_id !== Auth::id()) {
            $firstId = Task::where('group_id', $clicked->group_id)->orderBy('id')->value('id');
            $this->taskId = $firstId ?: $id;
        } else {
            $this->taskId = $id;
        }
        unset($this->task);

        $task = $this->task;

        if (!$task) {
            return;
        }

        $this->coTasks = $this->getCoTasks($task);

        if ($task->status === 'Не прочитано' && Auth::id() === $task->user_id) {
            $task->update(['status' => 'Выполняется']);
            TaskLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'status_changed',
                'description' => __('notifications.status_changed'),
            ]);
        }

        $this->logs = $task->logs()->with('user:id,name')->oldest()->get();
        $this->comments = $task->comments()->with('user')->oldest()->get();
    }

    public function getCoTasks($task): array|\Illuminate\Database\Eloquent\Collection
    {
        if ($task?->group_id) {
            return Task::with(['user', 'score', 'response'])->where('group_id', $task->group_id)->get();
        }

        return [];
    }

    #[On('profileClicked')]
    public function profileClicked($id): void
    {
        $this->profile = User::find($id);
        $this->dispatch('profile-show-modal');
    }

    public function updatedUpload(): void
    {
        $this->validate([
            'upload' => 'nullable|file|max:500000',
        ]);
    }

    public function storeResponse(): void
    {
        abort_unless($this->task && ! $this->task->response, 403);
        Gate::authorize('respond', $this->task);

        $this->validate([
            'description' => 'required|min:3',
            'upload' => 'nullable|file|max:500000',
        ]);

        $responseData = [
            'task_id' => $this->taskId,
            'user_id' => Auth::id(),
            'description' => $this->description,
        ];

        if ($this->upload) {
            $chars = ['+', ' ', '?', '[', ']', '/', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%'];
            $filename = time() . $this->upload->getClientOriginalName();
            $filename = str_replace($chars, '_', $filename);

            Storage::disk('local')->putFileAs('files/responses/', $this->upload, $filename);
            $responseData['filename'] = $filename;
        }

        $alreadyScored = $this->isAlreadyScored($this->task);

        $response = Response::create($responseData);
        $this->dispatch('success', msg: __($alreadyScored ? 'notifications.response_added_to_scored' : 'notifications.task_submitted_wait'));

        event(new TaskSubmittedEvent($response->task));

        $this->task->update(['status' => $alreadyScored ? 'Выполнено' : 'Ждет подтверждения']);
        TaskLog::create([
            'task_id' => $this->taskId,
            'user_id' => Auth::id(),
            'action' => 'submitted',
            'description' => __('notifications.task_submitted_for_confirmation'),
        ]);
        $this->refreshTask();
        $this->description = '';
    }

    /**
     * A group is scored all at once, members who have not submitted yet included. Work submitted
     * after that keeps the task confirmed, or its score would drop out of the KPI. Work sent back
     * for revision is still evaluated again.
     */
    private function isAlreadyScored(Task $task): bool
    {
        return $task->status === 'Выполнено'
            || ($task->total !== null && $task->status !== 'Дорабатывается');
    }

    public function storeComment($id): void
    {
        $comment = Comment::create([
            'task_id' => $id,
            'user_id' => Auth::id(),
            'comment' => $this->comment,
        ]);

        $this->comments = Comment::with('user')->where('task_id', $id)->oldest()->get();
        $this->comment = '';
        $this->dispatch('comment-added');

        $comment->load('task');
        $recipientId = Auth::id() === $comment->task->creator_id
            ? $comment->task->user_id
            : $comment->task->creator_id;

        event(new CommentStoredEvent($comment, $recipientId));
    }

    public function taskConfirmed($id): void
    {
        $this->errorMsg = null;
        $task = Task::with('score')->findOrFail($id);
        Gate::authorize('evaluate', $task);
        abort_unless($task->status === 'Ждет подтверждения', 403);
        $range = $task->scoreRange();

        if ($task->group_id) {
            $groupTasks = Task::where('group_id', $task->group_id)
                ->with(['score', 'user'])
                ->get();

            $totalGroupScore = 0;

            foreach ($groupTasks as $groupTask) {
                $scoreValue = $this->groupScores[$groupTask->id] ?? null;

                if (!is_numeric($scoreValue)) {
                    $this->errorMsg = __('notifications.enter_score_for') . ' ' . $groupTask->user->name;
                    return;
                }

                $memberRange = $groupTask->scoreRange();

                if ($memberRange) {
                    if ($scoreValue < $memberRange['min'] || $scoreValue > $memberRange['max']) {
                        $this->errorMsg = __('notifications.score_for') . ' ' . $groupTask->user->name . ' ' . __('notifications.must_be_between') . ' ' .
                            $memberRange['min'] . ' и ' . $memberRange['max'];
                        return;
                    }
                }

                $totalGroupScore += floatval($scoreValue);
            }

            if ($range && $totalGroupScore > $range['max']) {
                $this->errorMsg = __('notifications.sum_exceeds') . ' (' . $totalGroupScore . ') ' . __('notifications.exceeds_max') . ' (' . $range['max'] . ').';
                return;
            }

            // Save every member's score in one transaction and notify only afterwards,
            // so a failing notification can't leave the rest of the group unscored.
            DB::transaction(function () use ($groupTasks) {
                foreach ($groupTasks as $groupTask) {
                    $groupTask->update([
                        'status' => 'Выполнено',
                        'total' => floatval($this->groupScores[$groupTask->id]),
                        ...$this->onlySubcategory($groupTask),
                    ]);
                    TaskLog::create([
                        'task_id' => $groupTask->id,
                        'user_id' => Auth::id(),
                        'action' => 'confirmed',
                        'description' => __('notifications.task_confirmed_score') . ' ' . $this->groupScores[$groupTask->id],
                    ]);
                }
            });

            foreach ($groupTasks as $groupTask) {
                event(new TaskConfirmedEvent($groupTask));
            }
        } else {
            if ($range) {
                if (!isset($this->taskScore) ||
                    floatval($this->taskScore) < $range['min'] ||
                    floatval($this->taskScore) > $range['max']) {
                    $this->errorMsg = __('notifications.score_between') . ' ' .
                        $range['min'] . ' и ' . $range['max'];
                    return;
                }
            }

            $task->update([
                'status' => 'Выполнено',
                'total' => $range ? floatval($this->taskScore) : null,
                ...$this->onlySubcategory($task),
            ]);
            TaskLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'confirmed',
                'description' => __('notifications.task_confirmed') . ($range ? '. ' . __('notifications.task_confirmed_score') . ' ' . $this->taskScore : ''),
            ]);
            event(new TaskConfirmedEvent($task));
        }

        $this->taskId = $id;
        unset($this->task);
        $this->coTasks = $this->getCoTasks($this->task);
    }

    public function taskRejected($id): void
    {
        $task = Task::with('response')->findOrFail($id);
        Gate::authorize('evaluate', $task);
        abort_unless($task->status === 'Ждет подтверждения' && $task->response, 403);

        if ($task->response->filename) {
            Storage::delete('files/responses/' . $task->response->filename);
        }

        $task->response->delete();
        $task->update(['status' => 'Дорабатывается']);
        TaskLog::create([
            'task_id' => $task->id,
            'user_id' => Auth::id(),
            'action' => 'rejected',
            'description' => __('notifications.task_rejected'),
        ]);
        $this->refreshTask();
        event(new TaskRejectedEvent($task));
    }

    public function deleteComment($id): void
    {
        $comment = Comment::findOrFail($id);
        abort_unless((int) $comment->user_id === (int) Auth::id(), 403);

        $comment->delete();
        $this->comments = Comment::with('user')->where('task_id', $this->taskId)->oldest()->get();
    }

    public function reSubmit($id): void
    {
        $task = Task::with('response')->findOrFail($id);
        Gate::authorize('respond', $task);
        abort_unless($task->status === 'Ждет подтверждения' && $task->response, 403);

        if ($task->response->filename) {
            Storage::delete('files/responses/' . $task->response->filename);
        }

        $task->response->delete();
        $task->update(['status' => 'Выполняется']);
        TaskLog::create([
            'task_id' => $task->id,
            'user_id' => Auth::id(),
            'action' => 'resubmitted',
            'description' => __('notifications.submission_cancelled'),
        ]);
        $this->refreshTask();
    }

    public function changeUserInfo(): void
    {
        $this->validate([
            'phone' => 'required|min:9',
            'internal' => 'nullable|max:3',
        ]);

        $user = Auth::user();
        $user->phone = $this->phone;
        $user->internal = $this->internal;
        $user->save();

        $this->dispatch('success', msg: __('notifications.profile_updated'));
    }

    public function updatePassword(): void
    {
        $this->validate([
            'oldPassword' => 'required|min:6|max:20',
            'newPassword' => 'required|min:6|max:20',
            'confirmPassword' => 'required|same:newPassword',
        ]);

        if (Hash::check($this->oldPassword, auth()->user()->password)) {
            auth()->user()->update(['password' => bcrypt($this->newPassword)]);
            $this->dispatch('success', msg: __('notifications.password_changed'));
        } else {
            $this->dispatch('danger', msg: __('notifications.wrong_password'));
        }
    }

    public function render(): \Illuminate\Contracts\View\View
    {
        return view('livewire.view-modal', [
            'task' => $this->task,
        ]);
    }

    /**
     * The subcategory a 2026 methodology task without one gets when it is scored, if its
     * category has only one, so there is nothing to choose. Any other stays empty until it is
     * assigned.
     *
     * @return array{score_id?: int}
     */
    private function onlySubcategory(Task $task): array
    {
        if ($task->score_id || !$task->kpi_category_id) {
            return [];
        }

        $subcategories = (new TaskService())->subcategoriesOf($task->kpi_category_id);

        return $subcategories->count() === 1 ? ['score_id' => $subcategories->first()->id] : [];
    }

    private function refreshTask(): void
    {
        unset($this->task);
        $task = $this->task;

        if ($task) {
            $this->logs = $task->logs()->with('user:id,name')->oldest()->get();
            $this->coTasks = $this->getCoTasks($task);
        }
    }
}
