<?php

declare(strict_types=1);

use App\Modules\Notifications\Http\Controllers\InboxPageController;
use Illuminate\Support\Facades\Route;

// Workspace-scoped pages (walked by TenantIsolationTest).
Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/inbox', [InboxPageController::class, 'inbox'])->name('inbox.page');
        Route::get('/settings/notifications', [InboxPageController::class, 'settings'])->name('notifications.page');
    });
