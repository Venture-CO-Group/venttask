<?php

declare(strict_types=1);

use App\Modules\Collaboration\Http\Controllers\CommentController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'comment' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/tasks/{task}/timeline', [CommentController::class, 'timeline'])->name('tasks.timeline');
        Route::post('/tasks/{task}/comments', [CommentController::class, 'store'])->middleware('idempotent')->name('comments.store');
        Route::patch('/comments/{comment}', [CommentController::class, 'update'])->name('comments.update');
        Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
        Route::put('/comments/{comment}/pin', [CommentController::class, 'pin'])->name('comments.pin');
        Route::delete('/comments/{comment}/pin', [CommentController::class, 'unpin'])->name('comments.unpin');
        Route::put('/comments/{comment}/reactions', [CommentController::class, 'react'])->name('comments.react');
        Route::delete('/comments/{comment}/reactions', [CommentController::class, 'react'])->name('comments.unreact');
    });
