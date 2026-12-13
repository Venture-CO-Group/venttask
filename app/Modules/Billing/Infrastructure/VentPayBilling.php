<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Application\Actions\WriteBillingMirror;
use App\Modules\Billing\Application\Jobs\RefreshEntitlementsJob;
use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\BillingRefused;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Domain\Contracts\VentPayClient;
use App\Modules\Billing\Domain\EntitlementMapping;
use App\Modules\Billing\Domain\Entitlements;
use App\Modules\Billing\Domain\VentPayRefused;
use App\Modules\Billing\Domain\VentPayUnavailable;
use Illuminate\Support\Facades\Log;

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
    /** The subscription states a seat change makes sense for. */
    private const RUNNING = ['active', 'trialing', 'past_due'];

    public function __construct(
        private readonly BillingMirror $mirror,
        private readonly WriteBillingMirror $writer,
        private readonly VentPayClient $client,
    ) {}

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
     * spec 16 (per-seat): the running subscription's quantity becomes $seats, on its current plan
     * version (`reason: quantity_change`). No subscription yet: nothing to change (logged). ventPay
     * refusing (e.g. a quantity-only change on the same plan version, ventPay BACKLOG) is a 422.
     */
    public function changeSeatQuantity(string $workspaceId, int $seats, string $idempotencyKey): void
    {
        $mirror = $this->mirror->find($workspaceId);
        $subscription = $mirror['subscription_id'] ?? null;
        $version = $mirror['plan_version_id'] ?? null;
        if ($subscription === null || $version === null || ! in_array($mirror['subscription_state'] ?? null, self::RUNNING, true)) {
            Log::info('billing.seat_change_skipped', ['event' => 'billing.seat_change_skipped', 'workspace_id' => $workspaceId, 'seats' => $seats, 'reason' => 'no_running_subscription']);

            return;
        }
        if (($mirror['seats_quantity'] ?? null) === max(1, $seats)) {
            return;
        }

        try {
            $this->client->changeSubscription($subscription, $version, max(1, $seats), 'quantity_change', $idempotencyKey);
        } catch (VentPayRefused $e) {
            Log::warning('billing.seat_change_refused', ['event' => 'billing.seat_change_refused', 'workspace_id' => $workspaceId, 'status' => $e->status, 'problem' => $e->problem]);

            throw BillingRefused::refused();
        } catch (VentPayUnavailable) {
            throw BillingRefused::unreachable();
        }
        $this->writer->write($workspaceId, ['seats_quantity' => max(1, $seats), 'checked_at' => null]);
    }
}
