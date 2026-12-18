<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\OnlineStatusController;
use App\Http\Controllers\ChatController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Session\Middleware\StartSession;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

Route::middleware(['guest'])->group(function () {
    Route::middleware([
        EnsureFrontendRequestsAreStateful::class,
        StartSession::class
    ])->post('/login', function (Request $request) {
        Log::channel('taskforge')->debug('🔥 LOGIN ROUTE hit', [
            'cookies' => $request->cookies->all(),
            'headers' => $request->headers->all(),
            'session_id' => session()->getId(),
            'session_data' => $request->hasSession() ? $request->session()->all() : 'no session',
        ]);

        return app(AuthController::class)->login($request);
    });

    Route::post('/register', [AuthController::class, 'register']);
});

Route::middleware([
    EnsureFrontendRequestsAreStateful::class,
    StartSession::class,
    'auth:sanctum',
])->group(function () {
    Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
        $user = $request->user();

        return response()->json([
            'id'              => $user->id,
            'first_name'      => $user->first_name,
            'last_name'       => $user->last_name,
            'email'           => $user->email,
            'gender'          => $user->gender,
            'phone'           => $user->phone,
            'profile_picture' => $user->profile_picture,
        ]);
    });

    Route::get('/tasks/form-data', [TaskController::class, 'formData']);
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::post('/create_team', [TeamController::class, 'createTeam']);
    Route::match(['get', 'post'], '/teams/{id}/edit', [TeamController::class, 'editTeam']);
    Route::match(['get', 'post'], '/teams/{id}/edit_team_members', [TeamController::class, 'editTeamMembers']);
    Route::get('/all_teams', [TeamController::class, 'allTeams']);
    Route::post('/teams/{id}/members', [TeamController::class, 'addMember']);
    Route::delete('teams/{team_id}/members/{user_id}', [TeamController::class,'removeMember']);
    Route::get('/teams/my', [TeamController::class, 'myTeams']);
    Route::get('/team-overview/{team}', [TeamController::class, 'teamOverview']);
    Route::get('/teams/{team_id}/board', [TeamController::class, 'teamBoard']);
    Route::post('/create_task', [TaskController::class, 'createTask']);
    Route::patch('/task/{task_id}', [TaskController::class, 'updateTask']);
    Route::get('/tasks/{user_id?}', [TaskController::class, 'tasks']);
    Route::get('/task/{task_id?}', [TaskController::class, 'task']);
    Route::post('/users/search', [UserController::class, 'search']);
    Route::get('/comments', [CommentController::class, 'comments']);
    Route::post('/comments', [CommentController::class, 'create']);
    Route::post('/comments/{comment}/change', [CommentController::class, 'change']);
    Route::post('/comments/{comment}/reaction', [CommentController::class, 'reaction']);
    Route::post('/online/ping', [OnlineStatusController::class, 'ping']);
    Route::get('/online/my-teams', [OnlineStatusController::class, 'myTeamsOnline']);
    Route::get('/chat/conversations', [ChatController::class, 'conversations']);
    Route::get('/chat/contacts', [ChatController::class, 'contacts']);
    Route::post('/chat/groups', [ChatController::class, 'group']);
    Route::get('/chat/conversations/{conversation_id}/messages/{message_id}/image', [ChatController::class, 'image'])->whereNumber(['conversation_id', 'message_id']);
    Route::post('/chat/dm', [ChatController::class, 'dm']);
    Route::get('/chat/conversations/{conversation_id}/messages', [ChatController::class, 'messages'])->whereNumber('conversation_id');
    Route::post('/chat/conversations/{conversation_id}/messages', [ChatController::class, 'send'])->whereNumber('conversation_id');
    Route::post('/chat/conversations/{conversation_id}/seen', [ChatController::class, 'seen'])->whereNumber('conversation_id');
    Route::post('/logout', function (Request $request) {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out']);
    });
});

Route::get('/session-debug', function () {
    Log::channel('taskforge')->debug('🧪 Session Debug', [
        'session_id' => session()->getId(),
        'cookies' => request()->cookies->all(),
        'headers' => request()->headers->all(),
        'user' => request()->user(),
    ]);

    return response()->json(['status' => 'ok']);
});