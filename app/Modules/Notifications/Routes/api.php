<?php

declare(strict_types=1);

use App\Modules\Notifications\Http\Controllers\InboxController;
use App\Modules\Notifications\Http\Controllers\InternalFeedController;
use Illuminate\Support\Facades\Route;

// My own, across my workspaces (personal scope): the Inbox and my settings.
Route::prefix('/api/v1/me')
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.personal'])
    ->where(['notification' => '[0-9A-HJKMNP-TV-Z]{26}', 'mark' => 'read|unread|done|undone|later'])
    ->group(function (): void {
        Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
        Route::get('/inbox/count', [InboxController::class, 'count'])->name('inbox.count');
        Route::post('/inbox/read-all', [InboxController::class, 'readAll'])->name('inbox.read-all');
        Route::post('/inbox/{notification}/{mark}', [InboxController::class, 'mark'])->name('inbox.mark');
        Route::get('/notification-settings', [InboxController::class, 'settings'])->name('notifications.settings');
        Route::put('/notification-settings', [InboxController::class, 'saveSettings'])->name('notifications.settings.save');
    });

// /api/v1/w/{slug}: workspace-scoped (walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/projects/{project}/mute', [InboxController::class, 'muted'])->name('projects.muted');
        Route::put('/projects/{project}/mute', [InboxController::class, 'mute'])->name('projects.mute');
        Route::delete('/projects/{project}/mute', [InboxController::class, 'mute'])->name('projects.unmute');
    });

// spec 17 internal API, for ventHub (M5.7): a ventSSO service token with venttask.internal.read.
Route::get('/api/internal/v1/users/{sub}/notifications', InternalFeedController::class)
    ->where('sub', '[A-Za-z0-9-]{1,64}')
    ->middleware(['throttle:600,1', 'service.token:venttask.internal.read'])
    ->name('internal.users.notifications');
