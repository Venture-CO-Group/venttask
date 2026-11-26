<?php

declare(strict_types=1);

use App\Modules\Tasks\Http\Controllers\BoardController;
use App\Modules\Tasks\Http\Controllers\TaskController;
use App\Modules\Tasks\Http\Controllers\TrashController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/projects/{project}/tasks', BoardController::class)->name('projects.board');
        Route::get('/trash', TrashController::class)->name('trash.index');

        Route::post('/tasks', [TaskController::class, 'store'])->middleware('idempotent')->name('tasks.store');
        Route::post('/tasks/bulk', [TaskController::class, 'bulk'])->middleware('idempotent')->name('tasks.bulk');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
        Route::patch('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');
        Route::post('/tasks/{task}/restore', [TaskController::class, 'restore'])->middleware('idempotent')->name('tasks.restore');
        Route::post('/tasks/{task}/move', [TaskController::class, 'move'])->middleware('idempotent')->name('tasks.move');
        Route::get('/tasks/{task}/subtasks', [TaskController::class, 'subtasks'])->name('tasks.subtasks');
        Route::post('/tasks/{task}/projects', [TaskController::class, 'addProject'])->middleware('idempotent')->name('tasks.projects.store');
        Route::delete('/tasks/{task}/projects/{project}', [TaskController::class, 'removeProject'])->name('tasks.projects.destroy');
    });
