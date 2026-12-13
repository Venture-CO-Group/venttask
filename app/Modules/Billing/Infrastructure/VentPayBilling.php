<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Application\Actions\SyncSeatQuantity;
use App\Modules\Billing\Application\Jobs\RefreshEntitlementsJob;
use App\Modules\Billing\Application\Jobs\SyncSeatQuantityJob;
use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\BillingRefused;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Domain\EntitlementMapping;
use App\Modules\Billing\Domain\Entitlements;
use App\Modules\Billing\Domain\SeatSyncOutcome;
use App\Modules\Billing\Domain\VentPayUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The ventPay driver (VENTPAY_LIVE=true; spec 16, ADR-0013). Entitlements come from the mirror, never
 * from a call in the request: a snapshot older than five minutes (or none) queues a read-back (ETag,
 * so usually a 304), and a signed ventPay event queues one at once. The snapshot counts for 72 hours
 * after ventPay last answered. Before ventPay ever answered, the defaults apply (fails open); once it
 * has, a snapshot that grants nothing — no plan, revoked, a confirmed non-customer, or past the grace —
 * means the Free profile (`venttask.free_entitlements`). Rule 10: nothing is taken away here; M5.2
 * decides what happens to data above the Free limits.
 */
final class VentPayBilling implements Billing
{
    public function __construct(private readonly BillingMirror $mirror) {}

    public function entitlementsFor(string $workspaceId): Entitlements
    {
        /** @var array<string, int|bool> $defaults */
        $defaults = config('venttask.default_entitlements', []);
        $mirror = $this->mirror->find($workspaceId);
        if (BillingMirror::due($mirror)) {
            RefreshEntitlementsJob::dispatch($workspaceId)->afterCommit();
        }
        if ($mirror === null || $mirror['synced_at'] === null) {
            return new Entitlements($defaults);
        }
        if (! BillingMirror::usable($mirror)) {
            /** @var array<string, int|bool> $free */
            $free = config('venttask.free_entitlements', []);

            return new Entitlements($free);
        }

        return new Entitlements(EntitlementMapping::map($mirror['features'], $defaults));
    }

    /**
     * spec 16 (per-seat): the running subscription's quantity becomes $seats (ventPay 1.33.0 PATCH, the plan version
     * stays), under the caller's Idempotency-Key. No running subscription: nothing to change (logged). ventPay
     * refusing (a plan that carries no seats, a quantity above its tiers, a closed subscription) is a 422, silence a
     * 503. The automatic sync does not come through here: SyncSeatQuantityJob keys its own changes.
     */
    public function changeSeatQuantity(string $workspaceId, int $seats, string $idempotencyKey): void
    {
        try {
            // The job's own lock (WithoutOverlapping's key), so a caller and a queued sync never change the same subscription at once.
            $outcome = Cache::lock('laravel-queue-overlap:'.SyncSeatQuantityJob::class.':'.$workspaceId, 300)->block(10, function () use ($workspaceId, $seats, $idempotencyKey): SeatSyncOutcome {
                // Resolved here, not injected: the seat count (Seats) asks this driver for the guest allowance.
                return app(SyncSeatQuantity::class)->push($workspaceId, $seats, $idempotencyKey);
            });
        } catch (VentPayUnavailable|LockTimeoutException) {
            throw BillingRefused::unreachable();
        }
        if ($outcome === SeatSyncOutcome::Refused || $outcome === SeatSyncOutcome::Deferred) {
            throw BillingRefused::refused();
        }
    }
}
