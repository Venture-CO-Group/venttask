<?php

declare(strict_types=1);

use App\Modules\Platform\Http\Controllers\ChangelogFeedController;
use App\Modules\Platform\Http\Controllers\FrontDoorController;
use App\Modules\Platform\Http\Controllers\HealthController;
use App\Modules\Platform\Http\Controllers\IntegrationStatusController;
use App\Modules\Platform\Http\Controllers\LegalPageController;
use App\Modules\Platform\Http\Controllers\LivenessController;
use App\Modules\Platform\Http\Controllers\OfflinePageController;
use App\Modules\Platform\Http\Controllers\UndoController;
use App\Modules\Platform\Http\Middleware\RequireOpsToken;
use Illuminate\Support\Facades\Route;

// The unified Venture health format (application/health+json), outside the web group: no session, no cookie.
//   /up     — cheap liveness for deploy.sh and the container healthcheck: no dependency checks
//   /health — the per-dependency document ventHub reads: ~10 s cache, 503 only on fail
Route::get('/up', LivenessController::class)->name('platform.up');
Route::get('/health', HealthController::class)
    ->middleware(['throttle:60,1,health'])
    ->name('platform.health');

Route::get('/up/integrations', IntegrationStatusController::class)
    ->middleware(['throttle:30,1,ops', RequireOpsToken::class])
    ->name('platform.up.integrations');

// ADR-0005: the toast's Undo button. Personal scope: RLS hides tokens of workspaces left since.
Route::post('/api/v1/undo/{token}', UndoController::class)
    ->where('token', '[A-Za-z0-9_-]{43}')
    ->middleware(['web', 'auth', 'throttle:60,1,undo', 'workspace.personal'])
    ->name('platform.undo');

// M5.4: the installable app's offline page (cached on the device by public/sw.js). Deliberately
// outside the web group: no session, no cookie, no shared shell props — nothing personal to cache.
Route::get('/offline/{locale?}', OfflinePageController::class)
    ->where('locale', '[a-z]{2}')
    ->middleware(['throttle:60,1'])
    ->name('platform.offline');

// The public release notes ventHub reads (docs/integrations: changelog-feed). Outside the web group like
// the offline page: no session, no cookie — the same cacheable answer for everyone, never a redirect.
Route::get('/changelog.json', ChangelogFeedController::class)
    ->middleware(['throttle:60,1'])
    ->name('platform.changelog');

// The front door (owner decision 2026-12-26): no landing here — the ventSuite's is on ventureco.app.
// `/` opens the app (a guest signs in first), the old language addresses lead there for good.
Route::middleware(['web', 'throttle:120,1'])->group(function (): void {
    Route::get('/', FrontDoorController::class)->name('front-door');
    Route::permanentRedirect('/{locale}', '/')->where('locale', 'en|hu|de|ru|es')->name('front-door.locale');
    Route::get('/legal/{doc}/{locale}', LegalPageController::class)->where(['doc' => 'terms|privacy|dpa', 'locale' => 'en|hu|de|ru|es'])->name('legal');
});
