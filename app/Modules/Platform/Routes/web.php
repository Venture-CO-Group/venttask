<?php

declare(strict_types=1);

use App\Modules\Platform\Http\Controllers\IntegrationStatusController;
use App\Modules\Platform\Http\Controllers\OfflinePageController;
use App\Modules\Platform\Http\Controllers\UndoController;
use App\Modules\Platform\Http\Middleware\RequireOpsToken;
use Illuminate\Support\Facades\Route;

Route::get('/up/integrations', IntegrationStatusController::class)
    ->middleware(['throttle:30,1,ops', RequireOpsToken::class])
    ->name('platform.up.integrations');

// ADR-0005: the toast's Undo button. Personal scope: RLS hides tokens of workspaces left since.
Route::post('/api/v1/undo/{token}', UndoController::class)
    ->where('token', '[A-Za-z0-9_-]{43}')
    ->middleware(['web', 'auth', 'throttle:60,1,undo', 'workspace.personal'])
    ->name('platform.undo');

// M5.4: the installable app's offline page (cached by public/sw.js). No session data in it.
Route::get('/offline', OfflinePageController::class)
    ->middleware(['web', 'throttle:60,1'])
    ->name('platform.offline');
