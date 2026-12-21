<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Gate;
use App\Events\TaskCreatedEvent;
use App\Exports\WeeklyTasksExport;
use App\Models\File;
use App\Models\Repeat;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\TaskUser;
use App\Models\TelegramDb;
use App\Models\User;
use App\Traits\DownloadsPrivateFiles;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Http;

class TaskController extends Controller
{
    use DownloadsPrivateFiles;

    public $days = array(
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday'
    );

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|min:3|max:255',
            'deadline' => 'required|date_format:Y-m-d|after_or_equal:today',
            'score_id' => ['required', Rule::exists('scores', 'id')->where('is_active', true)],
            'file.*' => 'nullable|file|max:5000'
        ]);

        // $user = User::where('id', $request->user_id)->first();

        // if($user->role_id == 2){
        //     $creator = 2;
        // }else{
        //     $creator = $user->id;
        // }

        $new_deadline = $request->deadline;
        foreach($request->users as $usr){
            $user = User::where('id', $usr)->first();
            $task = Task::create([
                'creator_id' => $request->creator_id,
                'user_id' => $usr,
                'project_id' => $request->project_id,
                'sector_id' => $user->sector->id,
                'type_id' => 1,
                'priority_id' => 1,
                'score_id' => $request->score_id,
                'name' => $request->name,
                'deadline' => $new_deadline,
                'status' => 'Не прочитано',
                'planning_type' => $request->plan_type,
            ]);

            $task->executers()->sync($request->helpers, false);
            if($request->hasFile('file')){
                foreach($request->file as $file){
                    $filename = time().$file->getClientOriginalName();
                    preg_replace( '/[\r\n\t -]+/', '-', $filename );
                    Storage::disk('local')->putFileAs(
                        'files/',
                        $file,
                        $filename
                    );
                    $fileModel = new File;
                    $fileModel->task_id = $task->id;
                    $fileModel->name = $filename;
                    $fileModel->save();
                }
            }
            TaskLog::create([
                'task_id' => $task->id,
                'user_id' => $request->creator_id,
                'action' => 'created',
                'description' => __('notifications.log_task_created'),
            ]);

            event(new TaskCreatedEvent($task));
        }

    }

    public function update(Request $request)
    {
        $baseTask = Task::findOrFail($request->id);
        Gate::authorize('update', $baseTask);

        $request->validate([
            'name' => 'required|min:3|max:255',
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'exists:users,id',
            'score_id' => ['required', Rule::exists('scores', 'id')->where(
                fn (Builder $query) => $query->where('is_active', true)->orWhere('id', $baseTask->score_id)
            )],
            'file.*' => 'nullable|file|max:5000',
        ]);

        $groupId = $baseTask->group_id;

        $newDeadline = Carbon::parse($request->deadline);
        $isExtended = $newDeadline->gt(Carbon::parse($baseTask->deadline));

        $groupTasks = $groupId
            ? Task::where('group_id', $groupId)->get()
            : collect([$baseTask]);

        $existingUserIds = $groupTasks->pluck('user_id')->toArray();
        $newUserIds = $request->user_ids;

        // Remove all old grouped tasks if user_ids changed
        if (array_diff($existingUserIds, $newUserIds) || array_diff($newUserIds, $existingUserIds)) {
            foreach ($groupTasks as $task) {
                File::where('task_id', $task->id)->delete();
                $task->delete();
            }

            // If it was not grouped, we generate a new group_id
            $newGroupId = $groupId ?? now()->timestamp;

            foreach ($newUserIds as $userId) {
                $user = User::findOrFail($userId);
                $newTask = Task::create([
                    'group_id' => $newGroupId,
                    'creator_id' => $request->creator_id,
                    'user_id' => $userId,
                    'sector_id' => $user->sector_id,
                    'score_id' => $request->score_id,
                    'name' => $request->name,
                    'deadline' => $baseTask->deadline,
                    'extended_deadline' => $isExtended ? $newDeadline : null,
                    'status' => 'Не прочитано',
                    'overdue' => 0,
                ]);

                TaskLog::create([
                    'task_id' => $newTask->id,
                    'user_id' => auth()->id(),
                    'action' => 'users_changed',
                    'description' => __('notifications.log_responsible_changed'),
                ]);

                if ($isExtended) {
                    TaskLog::create([
                        'task_id' => $newTask->id,
                        'user_id' => auth()->id(),
                        'action' => 'deadline_extended',
                        'description' => __('notifications.log_deadline_extended') . ' ' . Carbon::parse($baseTask->deadline)->format('d.m.Y') . ' → ' . $newDeadline->format('d.m.Y'),
                    ]);
                }

                // Save files for each recreated task
                if ($request->hasFile('file')) {
                    foreach ($request->file as $file) {
                        $filename = time().$file->getClientOriginalName();
                        Storage::disk('local')->putFileAs('files/', $file, $filename);

                        File::create([
                            'task_id' => $newTask->id,
                            'name' => $filename,
                        ]);
                    }
                }
            }
        } else {
            // If user_ids didn't change, update existing grouped tasks
            foreach ($groupTasks as $task) {
                $user = User::findOrFail($task->user_id);
                $task->update([
                    'creator_id' => $request->creator_id,
                    'sector_id' => $user->sector_id,
                    'score_id' => $request->score_id,
                    'name' => $request->name,
                    'extended_deadline' => $isExtended ? $newDeadline : null,
                    'status' => in_array($task->status, ['Ждет подтверждения', 'Выполнено']) ? $task->status : 'Не прочитано',
                    'overdue' => 0,
                ]);

                if ($task->name !== $request->name || $task->score_id != $request->score_id) {
                    $changes = [];
                    if ($task->name !== $request->name) {
                        $changes[] = __('notifications.log_name');
                    }
                    if ($task->score_id != $request->score_id) {
                        $changes[] = __('notifications.log_category');
                    }
                    TaskLog::create([
                        'task_id' => $task->id,
                        'user_id' => auth()->id(),
                        'action' => 'edited',
                        'description' => __('notifications.log_task_edited') . ' ' . implode(', ', $changes),
                    ]);
                }

                if ($isExtended) {
                    TaskLog::create([
                        'task_id' => $task->id,
                        'user_id' => auth()->id(),
                        'action' => 'deadline_extended',
                        'description' => __('notifications.log_deadline_extended') . ' ' . Carbon::parse($baseTask->deadline)->format('d.m.Y') . ' → ' . $newDeadline->format('d.m.Y'),
                    ]);
                }

                // Replace old files
                File::where('task_id', $task->id)->delete();
                if ($request->hasFile('file')) {
                    foreach ($request->file as $file) {
                        $filename = time().$file->getClientOriginalName();
                        Storage::disk('local')->putFileAs('files/', $file, $filename);

                        File::create([
                            'task_id' => $task->id,
                            'name' => $filename,
                        ]);
                    }
                }
            }
        }
    }


    public function destroy($id)
    {
        $task = Task::where('id', $id)->first();

        $tasksToDelete = $task->group_id
            ? Task::where('group_id', $task->group_id)->get()
            : collect([$task]);

        foreach ($tasksToDelete as $t) {
            $executers = TaskUser::where('task_id', $t->id)->get();
            foreach ($executers as $executer) {
                $executer->delete();
            }

            if ($t->response) {
                if ($t->response->filename) {
                    Storage::delete('files/responses/' . $t->response->filename);
                }
                $t->response->delete();
            }

            if ($t->files) {
                foreach ($t->files as $file) {
                    Storage::delete('files/' . $file->name);
                    $file->delete();
                }
            }

            if ($t->repeat) {
                $t->repeat->delete();
            }

            $t->delete();
        }

        return back();
    }

    public function destroyRepeat($id){
        $repeat = Repeat::where('id', $id)->first();
        if($repeat)
            $repeat->delete();

        $tasks = Task::where('repeat_id', $repeat->id)->get();

        foreach($tasks as $task){
            $task->update([
                'repeat_id' => Null
            ]);
        }

        return back();
    }

    public function changeStatus(Request $request, $id){
        $task = Task::where('id', $id)->first();

        if($request->status == "Started"){
            $task->update(['status' => "Выполняется"]);
            TaskLog::create([
                'task_id' => $task->id,
                'user_id' => auth()->id(),
                'action' => 'status_changed',
                'description' => 'Статус изменён на: Выполняется',
            ]);
        }
        else if($request->status == "Submitted"){
            $task->update(['status' => "Ждет подтверждения"]);
            TaskLog::create([
                'task_id' => $task->id,
                'user_id' => auth()->id(),
                'action' => 'status_changed',
                'description' => 'Статус изменён на: Ждет подтверждения',
            ]);
        }
        return redirect()->back();
    }

    public function getTaskInfo($id){
        $task = Task::with(['executers', 'repeat'])->where('id', $id)->first();
        if($task->extended_deadline){
            $task->extended_deadline = \Carbon\Carbon::parse($task->extended_deadline)->format('Y-m-d');
        }

        if(isset($task->group_id)){
            $group_users = Task::select('user_id')->where('group_id', $task->group_id)->get()->pluck('user_id')->toArray();
        }else{
            $group_users = [$task->user_id];
        }

        return response()->json(['task' => $task, 'group_users' => $group_users]);
    }

    public function download($id){
        $file = File::findOrFail($id);
        return $this->downloadPrivateFile('files', $file->name);
    }

    public function responseDownload($filename){
        return $this->downloadPrivateFile('files/responses', $filename);
    }

    public function searchTasks(Request $request){
        $user = auth()->user();
        if($user->isDirector() || $user->isDeputy() || $user->isHead() || $user->isMailer() || $user->isHR() || $user->role_id == 2){
            $tasks = Task::select(['id', 'name'])->where('name', 'LIKE', "%{$request->term}%")->orWhere('description', 'LIKE', "%{$request->term}%")->latest()->get();
        }else{
            $tasks = Task::select(['id', 'name'])->where('name', 'LIKE', "%{$request->term}%")->where('user_id', $user->id)->latest()->get();
        }
        $users = User::select(['id', 'name'])->where('name', 'LIKE', "%{$request->term}%")->get();

        if($tasks){
            $tasks->map(function($res){
                $res->model = class_basename($res);
            });
        }

        if($users){
            $users->map(function($res){
                $res->model = class_basename($res);
            });
        }

        $results = $users->merge($tasks);

        return $results->toJson();
    }

    public function bulkStore(Request $request){

        $request->validate([
            'tasks' => 'required|array|min:1',
            'tasks.*.name' => 'required|string|max:255',
            'tasks.*.deadline' => 'required|date|after_or_equal:today',
            'tasks.*.workers' => 'required|array|min:1',
            'tasks.*.task_score' => [Rule::exists('scores', 'id')->where('is_active', true)],
        ]);

        foreach ($request->tasks as $taskData) {
            foreach ($taskData['workers'] as $workerId) {
                Task::create([
                    'creator_id' => auth()->id(),
                    'user_id' => $workerId,
                    'name' => $taskData['name'],
                    'description' => $taskData['description'] ?? null,
                    'deadline' => $taskData['deadline'],
                    'status' => 'Не прочитано',
                    'overdue' => false,
                    'sector_id' => User::find($workerId)->sector_id,
                    'score_id' => $taskData['task_score'],
                    'total' => null,
                ]);
            }
        }

        return redirect()->back()->with('success', __('notifications.all_tasks_created'));
    }

    public function exportWeeklyTasks()
    {
        return Excel::download(new WeeklyTasksExport, 'weekly-tasks.xlsx');
    }
}
