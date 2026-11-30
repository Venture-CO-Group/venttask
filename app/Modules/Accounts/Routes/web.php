<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\FocusController;
use App\Modules\Accounts\Http\Controllers\OutOfOfficeController;
use App\Modules\Accounts\Http\Controllers\PersonalDataController;
use App\Modules\Accounts\Http\Controllers\PersonalSettingsPageController;
use App\Modules\Accounts\Http\Controllers\PreferencesController;
use App\Modules\Accounts\Http\Controllers\ProfileController;
use App\Modules\Accounts\Http\Controllers\ProfileDetailsController;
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

    // M6.1 settings modal: always the signed-in person's own — no {sub} in any of these URLs.
    Route::middleware(['auth', 'throttle:240,1,settings'])->group(function (): void {
        Route::get('/api/v1/me/profile', [ProfileDetailsController::class, 'show'])->name('me.profile.details');
        Route::patch('/api/v1/me/profile', [ProfileDetailsController::class, 'update'])->name('me.profile.details.update');
        Route::patch('/api/v1/me/preferences', [PreferencesController::class, 'update'])->name('me.preferences.update');
        Route::get('/api/v1/me/out-of-office', [OutOfOfficeController::class, 'show'])->name('me.ooo.show');
        // The person who covers must share a workspace: checked in the personal scope (RLS).
        Route::put('/api/v1/me/out-of-office', [OutOfOfficeController::class, 'update'])->middleware('workspace.personal')->name('me.ooo.update');
        Route::delete('/api/v1/me/out-of-office', [OutOfOfficeController::class, 'destroy'])->name('me.ooo.destroy');
        // M6.4 U7: my Pomodoro (focus mode) — its state survives a reload, and holds my e-mail while I focus.
        Route::get('/api/v1/me/focus', [FocusController::class, 'show'])->name('me.focus.show');
        Route::put('/api/v1/me/focus', [FocusController::class, 'update'])->name('me.focus.update');
    });
});

// spec 18 (H33): ventSSO's signed webhooks — no session, no CSRF (the HMAC signature is the proof).
Route::post('/hooks/ventsso', VentSsoWebhookController::class)->middleware('throttle:120,1')->name('hooks.ventsso');

// M6.1: the settings modal's tabs as deep links, inside the workspace they were opened from. The
// old Settings · My data URL (spec 18, H33) leads to its tab.
Route::prefix('/w/{slug}')->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::redirect('/settings/account', '/w/{slug}/settings/my-data')->name('account.page');
        Route::get('/settings/{tab}', PersonalSettingsPageController::class)
            ->whereIn('tab', PersonalSettingsPageController::TABS)->name('settings.personal');
    });
