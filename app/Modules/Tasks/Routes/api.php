<?php

declare(strict_types=1);

use App\Modules\Tasks\Http\Controllers\BoardController;
use App\Modules\Tasks\Http\Controllers\FollowController;
use App\Modules\Tasks\Http\Controllers\InternalTodayController;
use App\Modules\Tasks\Http\Controllers\MyDayController;
use App\Modules\Tasks\Http\Controllers\TaskController;
use App\Modules\Tasks\Http\Controllers\TrashController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/projects/{project}/tasks', BoardController::class)->name('projects.board');
        Route::get('/trash', TrashController::class)->name('trash.index');
        // For good (rule 4: the client confirms): one task, one project, or everything the person can see.
        Route::delete('/trash', [TrashController::class, 'empty'])->name('trash.empty');
        Route::delete('/trash/tasks/{task}', [TrashController::class, 'purgeTask'])->name('trash.tasks.purge');
        Route::delete('/trash/projects/{project}', [TrashController::class, 'purgeProject'])->name('trash.projects.purge');

        Route::post('/tasks', [TaskController::class, 'store'])->middleware('idempotent')->name('tasks.store');
        Route::post('/tasks/bulk', [TaskController::class, 'bulk'])->middleware('idempotent')->name('tasks.bulk');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
        Route::patch('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');
        Route::post('/tasks/{task}/restore', [TaskController::class, 'restore'])->middleware('idempotent')->name('tasks.restore');
        Route::post('/tasks/{task}/move', [TaskController::class, 'move'])->middleware('idempotent')->name('tasks.move');
        Route::get('/tasks/{task}/subtasks', [TaskController::class, 'subtasks'])->name('tasks.subtasks');
        Route::get('/tasks/{task}/dependencies', [TaskController::class, 'dependencies'])->name('tasks.dependencies');
        Route::put('/tasks/{task}/dependencies', [TaskController::class, 'setDependencies'])->name('tasks.dependencies.set');
        Route::put('/tasks/{task}/follow', FollowController::class)->name('tasks.follow');
        Route::delete('/tasks/{task}/follow', FollowController::class)->name('tasks.unfollow');
        Route::post('/tasks/{task}/projects', [TaskController::class, 'addProject'])->middleware('idempotent')->name('tasks.projects.store');
        Route::delete('/tasks/{task}/projects/{project}', [TaskController::class, 'removeProject'])->name('tasks.projects.destroy');

        Route::post('/quick-add/parse', [MyDayController::class, 'parse'])->name('tasks.quick-add.parse');
        Route::post('/quick-add', [MyDayController::class, 'quickAdd'])->middleware('idempotent')->name('tasks.quick-add');
        Route::put('/tasks/{task}/my-day', [MyDayController::class, 'plan'])->name('tasks.my-day.plan');
        Route::delete('/tasks/{task}/my-day', [MyDayController::class, 'unplan'])->name('tasks.my-day.unplan');
    });

// The personal, cross-workspace My Day (spec 6, 5.5): RLS shows only the account's workspaces.
Route::middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.personal'])->group(function (): void {
    Route::get('/api/v1/me/day', [MyDayController::class, 'show'])->name('me.day');
    Route::put('/api/v1/me/day/order', [MyDayController::class, 'order'])->name('me.day.order');
});

// spec 17 internal API, for ventHub (M5.7): a ventSSO service token with venttask.internal.read.
Route::get('/api/internal/v1/users/{sub}/today', InternalTodayController::class)
    ->where('sub', '[A-Za-z0-9-]{1,64}')
    ->middleware(['throttle:600,1', 'service.token:venttask.internal.read'])
    ->name('internal.users.today');
