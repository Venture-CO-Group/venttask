<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Actions;

use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\Contracts\VentPayClient;
use App\Modules\Billing\Domain\CustomerRef;
use App\Modules\Billing\Domain\VentPayRefused;
use App\Modules\Billing\Domain\VentPayUnavailable;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks ventPay what a workspace may use and keeps the answer (spec 16, ADR-0013; ventPay
 * webhook-consumers.md 3.0.3): `GET /v1/entitlements` with the stored ETag — 200 replaces the snapshot,
 * 304 confirms it. A 404 never overwrites a snapshot that holds a plan (it may be a configuration
 * question; the 72-hour grace still runs out); for a workspace with no plan on record it is ventPay
 * saying "not a customer" — recorded as answered without a plan, so the Free profile applies. The subscription ventTask knows about (or one a signed event named)
 * is read back too, and kept only when ventPay says it is this workspace's. ventPay not answering
 * leaves the last snapshot in place; it counts for 72 hours from its last answer.
 */
final class RefreshEntitlements
{
    public function __construct(
        private readonly VentPayClient $client,
        private readonly BillingMirror $mirror,
        private readonly WriteBillingMirror $writer,
        private readonly AuditLog $audit,
        private readonly SyncSeatQuantity $seats,
    ) {}

    /** @throws VentPayUnavailable so a queued run is retried */
    public function handle(string $workspaceId, ?string $subscriptionHint = null): void
    {
        if (config('venttask.drivers.billing') !== 'ventpay') {
            return;
        }
        if (! $this->writer->workspaceLive($workspaceId)) {
            return;
        }
        $known = $this->mirror->find($workspaceId);
        $ref = CustomerRef::forWorkspace($workspaceId);

        try {
            $fetch = $this->client->entitlements($ref, $known['etag'] ?? null);
        } catch (VentPayRefused $e) {
            // A 4xx here is ventTask's set-up (scope, client), not the customer: keep what is known.
            $this->writer->write($workspaceId, ['checked_at' => now()]);
            Log::warning('ventpay.entitlements_refused', ['event' => 'ventpay.entitlements_refused', 'workspace_id' => $workspaceId, 'status' => $e->status, 'problem' => $e->problem]);

            return;
        } catch (VentPayUnavailable $e) {
            $this->writer->write($workspaceId, ['checked_at' => now()]);
            Log::warning('ventpay.entitlements_unavailable', ['event' => 'ventpay.entitlements_unavailable', 'workspace_id' => $workspaceId, 'error' => $e->getMessage()]);

            throw $e;
        }

        $columns = ['checked_at' => now()];
        $features = null;
        if ($fetch->outcome === 'fresh' && $fetch->snapshot !== null) {
            $s = $fetch->snapshot;
            $columns += [
                'plan' => $s->plan === null ? null : mb_substr($s->plan, 0, 64), 'status' => mb_substr($s->status, 0, 32), 'access' => $s->access,
                'valid_until' => $s->validUntil, 'cancel_at_period_end' => $s->cancelAtPeriodEnd,
                'etag' => mb_substr($s->etag, 0, 255), 'synced_at' => now(),
            ];
            $features = $s->features;
        } elseif ($fetch->outcome === 'not_modified') {
            $columns['synced_at'] = now();
        } else {
            Log::info('ventpay.customer_unknown', ['event' => 'ventpay.customer_unknown', 'workspace_id' => $workspaceId]);
            if (($known['plan'] ?? null) === null) {
                $columns += ['plan' => null, 'access' => null, 'status' => 'none', 'etag' => null, 'synced_at' => now()];
            }
        }
        $columns += $this->subscription($workspaceId, $ref, $subscriptionHint ?? ($known['subscription_id'] ?? null));
        // ventPay's number replaced ours: the next seat change must not reuse a key an earlier (lost-answer) one may hold.
        if (isset($columns['seats_quantity']) && ($known['seats_quantity'] ?? null) !== $columns['seats_quantity']) {
            $columns['seats_changes'] = new Expression('seats_changes + 1');
        }
        $changed = $features !== null && (($known['plan'] ?? null) !== $columns['plan'] || ($known['access'] ?? null) !== $columns['access']);
        $this->writer->write($workspaceId, $columns, $features, $changed ? fn () => $this->audit->record('billing.plan_changed', $workspaceId, 'workspace', $workspaceId,
            ['plan' => $known['plan'] ?? null, 'access' => $known['access'] ?? null],
            ['plan' => $columns['plan'], 'access' => $columns['access']], BillingMirror::ACTOR) : null);
        // Last: with the plan, features and quantity just stored, is ventPay's seat count the billable one?
        try {
            $this->seats->reconcile($workspaceId);
        } catch (Throwable $e) {
            // The safety net must never fail the read-back it hangs off; the next read-back looks again.
            Log::warning('billing.seat_reconcile_failed', ['event' => 'billing.seat_reconcile_failed', 'workspace_id' => $workspaceId, 'error' => $e::class]);
        }
    }

    /**
     * The subscription, read back — kept only when ventPay says it belongs to this workspace.
     *
     * @return array<string, mixed>
     */
    private function subscription(string $workspaceId, string $ref, ?string $subscriptionId): array
    {
        if ($subscriptionId === null || $subscriptionId === '') {
            return [];
        }

        try {
            $subscription = $this->client->subscription($subscriptionId);
        } catch (VentPayUnavailable|VentPayRefused) {
            return [];
        }
        if ($subscription === null || $subscription['customer_ref'] !== $ref) {
            Log::info('ventpay.subscription_not_ours', ['event' => 'ventpay.subscription_not_ours', 'workspace_id' => $workspaceId]);

            return [];
        }

        // The seat count is ventPay's to say (1.33.0): what the read-back answers replaces what ventTask last sent.
        return ['subscription_id' => $subscription['id'], 'plan_version_id' => $subscription['plan_version_id'], 'subscription_state' => mb_substr($subscription['state'], 0, 32)]
            + ($subscription['quantity'] === null ? [] : ['seats_quantity' => $subscription['quantity']]);
    }
}
