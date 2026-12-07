<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateTaskRequest;
use Illuminate\Http\Request;
use App\Models\Task;
use App\Models\TaskFile;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class TaskController extends Controller
{
    public function createTask(CreateTaskRequest $request)
    {
        try {
            $request->validate([
                'file' => 'nullable|file|mimes:jpg,jpeg,png,pdf,zip,txt,docx,doc,xls,xlsx|max:102400',
            ]);

            $title = trim($request->input('title'));
            $title = mb_convert_case($title, MB_CASE_TITLE, 'UTF-8');

            if (mb_strlen($title) < 2) {
                return response()->json(['errors' => ['title' => ['Invalid task title.']]], 422);
            }

            $task = Task::create([
                'title'       => $title,
                'description' => $request->input('description'),
                'priority'    => $request->input('priority'),
                'status'      => $request->filled('assigned_to') ? 'new' : 'unassigned',
                'assigned_to' => $request->filled('assigned_to') ? $request->input('assigned_to') : null,
                'team'        => (int) $request->input('team'),
                'created_by'  => $request->user()->id,
            ]);

            if ($request->hasFile('files')) {
                foreach ($request->file('files') as $file) {
                    $size = (int) ($file->getSize() ?? 0);

                    $ext = strtolower($file->extension());
                    $uid = (int) $request->user()->id;

                    $filename = sprintf('%d_%d_%s_%04d.%s',
                        $task->id, $uid, now()->format('Ymd_His'), random_int(0, 9999), $ext
                    );

                    $dir = public_path("uploads/tasks/{$task->id}");
                    if (!\Illuminate\Support\Facades\File::exists($dir)) {
                        \Illuminate\Support\Facades\File::makeDirectory($dir, 0755, true);
                    }

                    $file->move($dir, $filename);

                    TaskFile::create([
                        'task_id'    => $task->id,
                        'user_id'    => $uid,
                        'path'       => "uploads/tasks/{$task->id}/{$filename}",
                        'size_bytes' => $size,
                    ]);
                }
            }

            return response()->json([
                'message' => 'Task created successfully!',
                'task_id' => $task->id,
            ], 201);
        } catch (\Throwable $e) {
            Log::channel('taskforge')->info('Task creation error: '.$e->getMessage());
            return response()->json(['error' => 'Server error'], 500);
        }
    }

    public function task(int $task_id)
    {
        try {
            $task = Task::select('id','title','description','status','priority','created_at','team','created_by','assigned_to')
                ->with([
                    'team:id,name',
                    'created_by:id,first_name,last_name,profile_picture',
                    'assigned_to:id,first_name,last_name,profile_picture',
                    'comments' => fn($q) => $q->select('id','task_id','user_id','comment','created_at')
                                            ->orderBy('created_at','asc')
                                            ->with('user:id,first_name,last_name,profile_picture'),
                    'files:id,task_id,path,size_bytes,created_at',
                ])
                ->findOrFail($task_id);

            $task->files->transform(function ($file) {
                $file->url  = asset($file->path);
                $file->name = basename($file->path);
                return $file;
            });

            return response()->json($task);
        } catch (\Throwable $e) {
            Log::channel('taskforge')->error('Error while loading task: ', [
                'task_id' => $task_id,
                'msg'     => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return response()->json(['message' => 'Server error.'], 500);
        }
    }

    public function updateTask(Request $request, int $id)
    {
        try {
            $data = $request->validate([
                'title'        => 'nullable|string|max:255',
                'description'  => 'nullable|string',
                'assigned_to'  => 'nullable|integer|exists:users,id',
                'team'         => 'nullable|integer|exists:teams,id',
                'status'       => 'nullable|string|in:unassigned,new,pending,in_progress,blocked,for_review,completed,closed',
                'priority'     => 'nullable|string|in:low,medium,high,critical',
                'closure_note' => 'nullable|string|min:20',
            ]);

            $task = Task::findOrFail($id);
            $assignedBefore = $task->assigned_to;
            $statusBefore   = $task->status;

            if (array_key_exists('title', $data)) {
                $task->title = $data['title'];
            }

            if (array_key_exists('description', $data)) {
                $task->description = $data['description'];
            }

            if (array_key_exists('team', $data)) {
                $task->team = $data['team'];
            }

            if (array_key_exists('priority', $data)) {
                $task->priority = $data['priority'];
            }

            if (array_key_exists('assigned_to', $data)) {
                $task->assigned_to = $data['assigned_to'];
            }

            if (array_key_exists('status', $data)) {
                $task->status = $data['status'];
            }

            $restrictedStatuses = ['for_review', 'completed', 'closed'];

            if (
                $task->status !== $statusBefore &&
                in_array($task->status, $restrictedStatuses, true) &&
                in_array($task->priority, ['high', 'critical'], true)
            ) {
                return response()->json([
                    'message' => 'Tasks with High or Critical priority cannot be moved to For Review, Completed or Closed. Lower the priority first.',
                    'errors' => [
                        'status' => [
                            'Tasks with High or Critical priority cannot be moved to For Review, Completed or Closed. Lower the priority first.'
                        ]
                    ]
                ], 422);
            }

            if ($task->status === 'closed') {
                if (
                    !array_key_exists('closure_note', $data) ||
                    !is_string($data['closure_note']) ||
                    mb_strlen(trim($data['closure_note'])) < 20
                ) {
                    return response()->json([
                        'message' => 'Closure note must be at least 20 characters when closing a task.',
                        'errors' => [
                            'closure_note' => [
                                'Closure note must be at least 20 characters when closing a task.'
                            ]
                        ]
                    ], 422);
                }

                $task->closure_note = trim($data['closure_note']);
                $task->closed_by = $request->user()->id;
            } else {
                if ($statusBefore === 'closed') {
                    $task->closed_by = null;
                    $task->closure_note = null;
                }
            }

            $this->normalizeTaskAssignmentAndStatus($task, $data, $assignedBefore);

            $task->save();

            $task->load(['team', 'assigned_to', 'created_by', 'closed_by', 'files']);

            return response()->json($task);
        } catch (\Throwable $e) {
            Log::channel('taskforge')->error('updateTask error: '.$e->getMessage());

            return response()->json([
                'message' => 'Update failed'
            ], 422);
        }
    }

    public function tasks(Request $request, $user_id = null)
    {
        try {
            $perPage = (int) $request->query('per_page', 12);
            $page    = max(1, (int) $request->query('page', 1));

            $sorts   = ['status', 'priority', 'team', 'created_at'];
            $sortBy  = $request->query('sort_by');
            $sortDir = strtolower($request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

            $tasksQuery = Task::select(
                    'id',
                    'title',
                    'description',
                    'status',
                    'priority',
                    'assigned_to',
                    'created_at',
                    'team'
                )
                ->with([
                    'team:id,name',
                    'assigned_to:id,first_name,last_name',
                ])
                ->where('status', '!=', 'closed');

            if (!empty($user_id)) {
                $tasksQuery->where('assigned_to', $user_id);
            }

            if ($sortBy && in_array($sortBy, $sorts, true)) {
                $tasksQuery->reorder()
                           ->orderBy($sortBy, $sortDir)
                           ->orderBy('id', 'asc');
            } else {
                if (empty($user_id)) {
                    $tasksQuery->reorder()
                        ->orderByRaw("
                            CASE
                                WHEN priority = 'critical' AND assigned_to IS NULL THEN 1
                                WHEN priority = 'critical' AND assigned_to IS NOT NULL THEN 2
                                WHEN priority = 'high' AND assigned_to IS NULL THEN 3
                                WHEN priority = 'high' AND assigned_to IS NOT NULL THEN 4
                                WHEN assigned_to IS NULL THEN 5
                                ELSE 6
                            END ASC
                        ")
                        ->orderBy('created_at', 'desc')
                        ->orderBy('id', 'desc');
                } else {
                    $tasksQuery->reorder()
                        ->orderByRaw("
                            CASE priority
                                WHEN 'critical' THEN 1
                                WHEN 'high' THEN 2
                                WHEN 'medium' THEN 3
                                WHEN 'low' THEN 4
                                ELSE 5
                            END ASC
                        ")
                        ->orderBy('created_at', 'desc')
                        ->orderBy('id', 'desc');
                }
            }

            $tasks = $tasksQuery->paginate($perPage, ['*'], 'page', $page);

            $tasks->getCollection()->transform(function ($task) {
                $task->status_label = ucwords(str_replace('_', ' ', $task->status));
                return $task;
            });

            return response()->json($tasks);
        } catch (\Throwable $e) {
            Log::channel('taskforge')->error('allTasks error', ['e' => $e->getMessage()]);
            return response()->json(['message' => 'Server error'], 500);
        }        
    }

    private function normalizeTaskAssignmentAndStatus(Task $task, array $data, $assignedBefore = null): void
    {
        $hasStatus = array_key_exists('status', $data);
        $hasAssignedTo = array_key_exists('assigned_to', $data);

        if ($hasStatus && $data['status'] === 'unassigned') {
            $task->status = 'unassigned';
            $task->assigned_to = null;
            return;
        }

        if (
            array_key_exists('assigned_to', $data) &&
            $assignedBefore !== null &&
            $task->assigned_to !== null &&
            (int) $assignedBefore !== (int) $task->assigned_to
        ) {
            $task->status = 'new';
        }

        if ($hasAssignedTo) {
            if ($data['assigned_to'] === null) {
                $task->assigned_to = null;
                $task->status = 'unassigned';
                return;
            }

            if ($assignedBefore === null || $task->status === 'unassigned') {
                $task->status = 'new';
            }
        }

        if ($task->assigned_to === null && $task->status !== 'unassigned') {
            $task->status = 'unassigned';
        }
    }

    public function formData()
    {
        try {
            $teams = Team::select('id', 'name')->get();
            $users = User::select('id', 'first_name', 'last_name')->get();

            return response()->json([
                'teams' => $teams,
                'users' => $users,
            ]);
        } catch (\Throwable $e) {
            Log::channel('taskforge')->info('formData error: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch data'], 500);
        }
    }
}