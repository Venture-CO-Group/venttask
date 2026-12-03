<?php

declare(strict_types=1);

use App\Modules\Api\Http\Controllers\WebhooksController;
use Illuminate\Support\Facades\Route;

// M7.7 (ADR-0021): Settings · Webhooks — owners and admins; 404 for everyone else. Walked by the 404 test.
Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/w/{slug}/settings/webhooks', [WebhooksController::class, 'page'])
        ->where('slug', '[a-z0-9-]{1,64}')->middleware('workspace.scoped')->name('webhooks.page');

    Route::prefix('/api/v1/w/{slug}/webhooks')
        ->where(['slug' => '[a-z0-9-]{1,64}', 'endpoint' => '[0-9A-HJKMNP-TV-Z]{26}', 'delivery' => '[0-9A-HJKMNP-TV-Z]{26}'])
        ->middleware(['throttle:120,1,webhooks', 'workspace.scoped'])
        ->group(function (): void {
            Route::get('/', [WebhooksController::class, 'index'])->name('webhooks.index');
            // The answer carries the new secret once: never replayed from the idempotency store.
            Route::post('/', [WebhooksController::class, 'store'])->middleware(['idempotent:secret', 'throttle:20,1,webhook-write'])->name('webhooks.store');
            Route::patch('/{endpoint}', [WebhooksController::class, 'update'])->middleware('throttle:20,1,webhook-write')->name('webhooks.update');
            Route::put('/{endpoint}/active', [WebhooksController::class, 'active'])->middleware('throttle:20,1,webhook-write')->name('webhooks.active');
            Route::post('/{endpoint}/rotate', [WebhooksController::class, 'rotate'])->middleware(['idempotent:secret', 'throttle:10,1,webhook-rotate'])->name('webhooks.rotate');
            Route::delete('/{endpoint}', [WebhooksController::class, 'destroy'])->name('webhooks.destroy');
            // A ping reaches out to the URL at once: a few a minute per person.
            Route::post('/{endpoint}/ping', [WebhooksController::class, 'ping'])->middleware(['idempotent', 'throttle:6,1,webhook-ping'])->name('webhooks.ping');
            Route::get('/{endpoint}/deliveries', [WebhooksController::class, 'deliveries'])->name('webhooks.deliveries');
            Route::post('/{endpoint}/deliveries/{delivery}/retry', [WebhooksController::class, 'retry'])->middleware(['idempotent', 'throttle:30,1,webhook-retry'])->name('webhooks.retry');
        });
});
