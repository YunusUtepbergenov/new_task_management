<?php

namespace App\Livewire;

use App\Models\File;
use App\Models\Sector;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Component;

class EditTaskModal extends Component
{
    public $taskId, $name, $deadline, $category, $creatorId;
    public $userIds = [];
    public $errorMsg;
    public $filteredSectors = [];
    public $creators = [];
    public $categoryOptions = [];

    public function mount(): void
    {
        $user = Auth::user();
        $sectors = TaskService::cachedSectorsWithUsers();

        $this->filteredSectors = [];
        foreach ($sectors as $sector) {
            $sectorUsers = $sector->users->filter(function ($u) use ($user) {
                if ($user->isDirector() || $user->isMailer()) {
                    return true;
                }
                if ($user->isDeputy()) {
                    return !$u->isDirector() && (!$u->isDeputy() || $u->id == $user->id);
                }
                if ($user->isHead()) {
                    return !$u->isDirector() && !$u->isDeputy();
                }
                return false;
            });

            if ($sectorUsers->isNotEmpty()) {
                $this->filteredSectors[] = [
                    'name' => $sector->name,
                    'users' => $sectorUsers->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()->toArray(),
                ];
            }
        }

        $creatorsList = collect();
        if ($user->isDirector() || $user->isMailer() || $user->isHead()) {
            $creatorsList->push($user);
        } elseif ($user->isDeputy()) {
            foreach ($sectors as $sector) {
                foreach ($sector->users->whereIn('role_id', [2, 14, 19]) as $u) {
                    $creatorsList->push($u);
                }
            }
        }

        $this->creators = $creatorsList->unique('id')->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()->toArray();

        $this->categoryOptions = (new TaskService())->categoryOptions();
    }

    #[On('editTaskClicked')]
    public function loadTask(int $id): void
    {
        $this->reset(['taskId', 'name', 'deadline', 'category', 'creatorId', 'userIds', 'errorMsg']);

        $task = Task::find($id);

        if (!$task) {
            $this->dispatch('task-updated');
            return;
        }

        $this->taskId = $task->id;
        $this->name = $task->name;
        $this->category = TaskService::categoryValue($task);
        $this->creatorId = $task->creator_id;
        $this->deadline = $task->extended_deadline
            ? Carbon::parse($task->extended_deadline)->format('Y-m-d')
            : $task->deadline;

        if ($task->group_id) {
            $this->userIds = Task::where('group_id', $task->group_id)
                ->orderBy('id')
                ->pluck('user_id')
                ->toArray();
        } else {
            $this->userIds = [$task->user_id];
        }

        $this->dispatch('show-edit-modal');
        $this->dispatch('edit-form-loaded', [
            'category' => $this->category,
            'userIds' => $this->userIds,
            'creatorId' => $this->creatorId,
            'name' => $this->name,
            'deadline' => $this->deadline,
        ]);
    }

    public function taskUpdate(): void
    {
        $baseTask = Task::findOrFail($this->taskId);
        Gate::authorize('update', $baseTask);
        $currentCategory = TaskService::categoryValue($baseTask);
        $allowedCategories = (new TaskService())->categoryValues();

        if ($currentCategory !== null) {
            $allowedCategories[] = $currentCategory;
        }

        $this->validate([
            'name' => 'required|min:3|max:255',
            'userIds' => 'required|array|min:1',
            'userIds.*' => 'exists:users,id',
            'deadline' => 'required|date',
            'category' => ['required', Rule::in($allowedCategories)],
        ]);

        $categoryChanged = $this->category !== $currentCategory;
        $categoryColumns = $categoryChanged
            ? TaskService::categoryColumns($this->category)
            : $baseTask->only(['kpi_category_id', 'score_id']);

        $groupId = $baseTask->group_id;
        $deadlineColumns = $this->deadlineColumns($baseTask);
        $deadlineLog = $this->deadlineLog($baseTask);

        $groupTasks = $groupId
            ? Task::where('group_id', $groupId)->get()
            : collect([$baseTask]);

        $existingUserIds = $groupTasks->pluck('user_id')->toArray();
        $newUserIds = $this->userIds;

        if (array_diff($existingUserIds, $newUserIds) || array_diff($newUserIds, $existingUserIds)) {
            foreach ($groupTasks as $task) {
                File::where('task_id', $task->id)->delete();
                $task->delete();
            }

            $isMultiple = count($newUserIds) > 1;
            $newGroupId = $groupId ?? ($isMultiple ? Str::uuid()->toString() : null);
            $creatorId = $isMultiple ? Auth::id() : $this->creatorId;

            foreach ($newUserIds as $userId) {
                $user = User::findOrFail($userId);
                $newTask = Task::create([
                    'group_id' => $newGroupId,
                    'creator_id' => $creatorId,
                    'user_id' => $userId,
                    'sector_id' => $user->sector_id,
                    ...$categoryColumns,
                    'name' => $this->name,
                    ...$deadlineColumns,
                    'status' => 'Не прочитано',
                    'overdue' => 0,
                ]);

                TaskLog::create([
                    'task_id' => $newTask->id,
                    'user_id' => Auth::id(),
                    'action' => 'users_changed',
                    'description' => 'Ответственные сотрудники изменены',
                ]);

                if ($deadlineLog) {
                    TaskLog::create($deadlineLog + ['task_id' => $newTask->id, 'user_id' => Auth::id()]);
                }
            }
        } else {
            $oldName = $baseTask->name;

            foreach ($groupTasks as $task) {
                $user = User::findOrFail($task->user_id);
                $task->update([
                    'creator_id' => $this->creatorId,
                    'sector_id' => $user->sector_id,
                    ...$categoryColumns,
                    'name' => $this->name,
                    ...$deadlineColumns,
                    'status' => in_array($task->status, ['Ждет подтверждения', 'Выполнено'])
                        ? $task->status
                        : 'Не прочитано',
                    'overdue' => 0,
                ]);

                if ($oldName !== $this->name || $categoryChanged) {
                    $changes = [];
                    if ($oldName !== $this->name) {
                        $changes[] = 'название';
                    }
                    if ($categoryChanged) {
                        $changes[] = 'категория';
                    }
                    TaskLog::create([
                        'task_id' => $task->id,
                        'user_id' => Auth::id(),
                        'action' => 'edited',
                        'description' => 'Задача изменена: ' . implode(', ', $changes),
                    ]);
                }

                if ($deadlineLog) {
                    TaskLog::create($deadlineLog + ['task_id' => $task->id, 'user_id' => Auth::id()]);
                }
            }
        }

        $this->dispatch('close-edit-modal');
        $this->dispatch('task-updated');
        $this->dispatch('success', msg: 'Задача успешно изменена.');
    }

    /**
     * The deadline columns for the date chosen in the window. A date after the deadline the task
     * was given extends it; an earlier one, or that same day, becomes the deadline itself.
     *
     * @return array{deadline: string, extended_deadline: ?Carbon}
     */
    private function deadlineColumns(Task $task): array
    {
        $given = Carbon::parse($task->deadline)->startOfDay();
        $chosen = Carbon::parse($this->deadline)->startOfDay();

        return $chosen->gt($given)
            ? ['deadline' => $given->toDateString(), 'extended_deadline' => $chosen]
            : ['deadline' => $chosen->toDateString(), 'extended_deadline' => null];
    }

    /**
     * The history entry for the date chosen in the window, or null when the task stays due the
     * same day: "extended" for a later date, "changed" for an earlier one.
     *
     * @return array{action: string, description: string}|null
     */
    private function deadlineLog(Task $task): ?array
    {
        $due = Carbon::parse($task->extended_deadline ?? $task->deadline)->startOfDay();
        $chosen = Carbon::parse($this->deadline)->startOfDay();

        if ($chosen->equalTo($due)) {
            return null;
        }

        $isLater = $chosen->gt($due);

        return [
            'action' => $isLater ? 'deadline_extended' : 'deadline_changed',
            'description' => ($isLater ? 'Срок продлён: ' : 'Срок изменён: ').$due->format('d.m.Y').' → '.$chosen->format('d.m.Y'),
        ];
    }

    public function render(): \Illuminate\Contracts\View\View
    {
        return view('livewire.edit-task-modal');
    }
}
