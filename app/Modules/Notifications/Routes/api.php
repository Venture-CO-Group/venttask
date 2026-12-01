<?php

declare(strict_types=1);

use App\Modules\Notifications\Http\Controllers\InboxController;
use App\Modules\Notifications\Http\Controllers\InternalFeedController;
use App\Modules\Notifications\Http\Controllers\PushController;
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
        // M6.10 extra 6: "Send test notification" — the summary e-mail's preview (the push test is /push/test).
        Route::post('/notification-settings/test-digest', [InboxController::class, 'testDigest'])->middleware(['idempotent', 'throttle:6,1,digest-test'])->name('notifications.test-digest');
        // M6.7 E5: this browser's push subscription, a test, and what a woken service worker shows.
        Route::get('/push', [PushController::class, 'status'])->name('push.status');
        Route::put('/push/subscription', [PushController::class, 'subscribe'])->middleware('throttle:30,1,push-device')->name('push.subscribe');
        Route::delete('/push/subscription', [PushController::class, 'unsubscribe'])->middleware('throttle:30,1,push-device')->name('push.unsubscribe');
        Route::post('/push/test', [PushController::class, 'test'])->middleware(['idempotent', 'throttle:6,1,push-test'])->name('push.test');
        Route::get('/push/lines', [PushController::class, 'lines'])->middleware('throttle:120,1,push-lines')->name('push.lines');
    });

// /api/v1/w/{slug}: workspace-scoped (walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/me/notification-mutes', [InboxController::class, 'mutes'])->name('notifications.mutes');
        Route::get('/projects/{project}/mute', [InboxController::class, 'muted'])->name('projects.muted');
        Route::put('/projects/{project}/mute', [InboxController::class, 'mute'])->name('projects.mute');
        Route::delete('/projects/{project}/mute', [InboxController::class, 'mute'])->name('projects.unmute');
    });

// spec 17 internal API, for ventHub (M5.7): a ventSSO service token with venttask.internal.read.
Route::get('/api/internal/v1/users/{sub}/notifications', InternalFeedController::class)
    ->where('sub', '[A-Za-z0-9-]{1,64}')
    ->middleware(['throttle:600,1', 'service.token:venttask.internal.read'])
    ->name('internal.users.notifications');
