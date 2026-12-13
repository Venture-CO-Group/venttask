<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\BillingController;
use App\Modules\Billing\Http\Controllers\VentPayWebhookController;
use Illuminate\Support\Facades\Route;

// spec 17: ventPay's signed events — no session, no CSRF (the HMAC signature is the proof).
Route::post('/webhooks/ventpay', VentPayWebhookController::class)->middleware('throttle:600,1,ventpay-webhook')->name('webhooks.ventpay');

// M5.1 (spec 16): Settings · Billing — workspace owners only; 404 for everyone else.
Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/w/{slug}/settings/billing', [BillingController::class, 'page'])
        ->where('slug', '[a-z0-9-]{1,64}')->middleware('workspace.scoped')->name('billing.page');

    Route::prefix('/api/v1/w/{slug}/billing')
        ->where(['slug' => '[a-z0-9-]{1,64}'])
        ->middleware(['throttle:60,1,billing', 'workspace.scoped'])
        ->group(function (): void {
            // idempotent:secret — the answer is a bearer link to a hosted payment / card page: never kept, a replay is 409.
            Route::get('/', [BillingController::class, 'show'])->name('billing.show');
            Route::post('/checkout', [BillingController::class, 'checkout'])->middleware(['idempotent:secret', 'throttle:10,1,billing-checkout'])->name('billing.checkout');
            Route::post('/portal', [BillingController::class, 'portal'])->middleware(['idempotent:secret', 'throttle:10,1,billing-portal'])->name('billing.portal');
        });
});
