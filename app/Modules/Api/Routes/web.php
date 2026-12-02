<?php

declare(strict_types=1);

use App\Modules\Api\Http\Controllers\ApiTokensController;
use Illuminate\Support\Facades\Route;

/*
 * M7.6 (ADR-0020): Workspace settings → API keys. Session only: none of these routes carries the
 * `api.token` mark, so a key never manages keys (it gets 404). Walked by the 404 tests like every
 * workspace route.
 */
// A key's id is a ULID (Crockford base32, 26 characters).
$ulid = '[0-9A-HJKMNP-TV-Z]{26}';

Route::middleware(['web', 'auth'])->group(function () use ($ulid): void {
    Route::get('/w/{slug}/settings/api-keys', [ApiTokensController::class, 'page'])
        ->where('slug', '[a-z0-9-]{1,64}')->middleware('workspace.scoped')->name('api-keys.page');

    Route::prefix('/api/v1/w/{slug}')
        ->where(['slug' => '[a-z0-9-]{1,64}', 'token' => $ulid])
        ->middleware(['throttle:120,1,api-tokens', 'workspace.scoped'])
        ->group(function (): void {
            Route::get('/api-tokens', [ApiTokensController::class, 'index'])->name('api-tokens.index');
            Route::post('/api-tokens', [ApiTokensController::class, 'store'])->middleware(['idempotent:secret', 'throttle:20,1,api-token-create'])->name('api-tokens.store');
            Route::delete('/api-tokens/{token}', [ApiTokensController::class, 'destroy'])->name('api-tokens.destroy');
        });
});
