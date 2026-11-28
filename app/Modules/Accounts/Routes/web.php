<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\AccountPageController;
use App\Modules\Accounts\Http\Controllers\PersonalDataController;
use App\Modules\Accounts\Http\Controllers\ProfileController;
use App\Modules\Accounts\Http\Controllers\VentSsoController;
use App\Modules\Accounts\Http\Controllers\VentSsoWebhookController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->group(function (): void {
    Route::middleware(['guest', 'throttle:30,1,sign-in'])->group(function (): void {
        Route::get('/auth/redirect', [VentSsoController::class, 'redirect'])->name('login');
        Route::get('/auth/callback', [VentSsoController::class, 'callback'])->name('auth.callback');
    });

    Route::post('/auth/logout', [VentSsoController::class, 'logout'])->middleware('auth')->name('logout');
    Route::get('/signed-out', [VentSsoController::class, 'signedOut'])->name('signed-out');

    // spec 18 (H33): the right of access — in the person's own scope (RLS: only their workspaces).
    Route::get('/me/export', PersonalDataController::class)->middleware(['auth', 'throttle:5,60', 'workspace.personal'])->name('me.export');

    Route::patch('/me/profile', [ProfileController::class, 'update'])->middleware(['auth', 'throttle:30,1,profile'])->name('me.profile.update');
});

// spec 18 (H33): ventSSO's signed webhooks — no session, no CSRF (the HMAC signature is the proof).
Route::post('/hooks/ventsso', VentSsoWebhookController::class)->middleware('throttle:120,1')->name('hooks.ventsso');

// Settings · My data (spec 18, H33), inside the workspace the settings were opened from.
Route::prefix('/w/{slug}')->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->get('/settings/account', AccountPageController::class)->name('account.page');
