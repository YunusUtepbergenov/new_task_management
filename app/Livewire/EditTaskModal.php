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

        if ($categoryChanged && $categoryColumns['score_id'] === null && $baseTask->total !== null) {
            $this->addError('category', __('tasks.scored_task_category_locked'));

            return;
        }

        $groupId = $baseTask->group_id;

        $newDeadline = Carbon::parse($this->deadline);
        $isExtended = $newDeadline->gt(Carbon::parse($baseTask->deadline));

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
                    'deadline' => $baseTask->deadline,
                    'extended_deadline' => $isExtended ? $newDeadline : null,
                    'status' => 'Не прочитано',
                    'overdue' => 0,
                ]);

                TaskLog::create([
                    'task_id' => $newTask->id,
                    'user_id' => Auth::id(),
                    'action' => 'users_changed',
                    'description' => 'Ответственные сотрудники изменены',
                ]);

                if ($isExtended) {
                    TaskLog::create([
                        'task_id' => $newTask->id,
                        'user_id' => Auth::id(),
                        'action' => 'deadline_extended',
                        'description' => 'Срок продлён: ' . Carbon::parse($baseTask->deadline)->format('d.m.Y') . ' → ' . $newDeadline->format('d.m.Y'),
                    ]);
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
                    'extended_deadline' => $isExtended ? $newDeadline : null,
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

                if ($isExtended) {
                    TaskLog::create([
                        'task_id' => $task->id,
                        'user_id' => Auth::id(),
                        'action' => 'deadline_extended',
                        'description' => 'Срок продлён: ' . Carbon::parse($baseTask->deadline)->format('d.m.Y') . ' → ' . $newDeadline->format('d.m.Y'),
                    ]);
                }
            }
        }

        $this->dispatch('close-edit-modal');
        $this->dispatch('task-updated');
        $this->dispatch('success', msg: 'Задача успешно изменена.');
    }

    public function render(): \Illuminate\Contracts\View\View
    {
        return view('livewire.edit-task-modal');
    }
}
