<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Actions;

use App\Modules\Billing\Application\Jobs\RefreshEntitlementsJob;
use App\Modules\Billing\Application\Jobs\SyncSeatQuantityJob;
use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\Contracts\VentPayClient;
use App\Modules\Billing\Domain\SeatSyncOutcome;
use App\Modules\Billing\Domain\VentPayRefused;
use App\Modules\Billing\Domain\VentPayUnavailable;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Application\Queries\Seats;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Log;

/**
 * Keeps ventPay's seat count (PATCH /v1/subscriptions/{id}, ventPay 1.33.0) equal to the workspace's billable
 * seats — HUMAN-QUEUE H6 step 5. The billable seats are the ones the plan counts (Seats::of()['used']: owners,
 * admins, members, and the guests above the plan's guest allowance, spec 16), at least one.
 *
 * Only with the ventPay driver, only for a running subscription on a per-seat plan (`venttask.ventpay.seats.plans`).
 * The Idempotency-Key is workspace + target quantity + `seats_changes` (the confirmed changes so far): a retry of
 * the same change repeats it, the next change gets a new one even when it returns to an earlier quantity. The
 * mirror's `seats_quantity` is what the entitlement read-back last said (GET /v1/subscriptions/{id}) — the truth;
 * what this writes after a 200 is only a stop-gap until that read-back, which `checked_at = null` asks for.
 *
 * Never from a request: SyncSeatQuantityJob runs it, debounced.
 */
final class SyncSeatQuantity
{
    /** What ventPay's answer ends: the deferral and the remembered refusal. */
    private const CLEARED = ['seats_deferred_until' => null, 'seats_refusal' => null, 'seats_refusal_code' => null, 'seats_refusal_at' => null];

    /** The 422 problems that say "ventPay will not take this number on this price" — the only refusals worth remembering. */
    private const CONTENT_REFUSALS = ['quantity-not-applicable', 'quantity-above-price-tiers', 'not-proratable-by-day'];

    /** The subscription states a seat change makes sense for. */
    private const RUNNING = ['active', 'trialing', 'past_due'];

    public function __construct(
        private readonly VentPayClient $client,
        private readonly BillingMirror $mirror,
        private readonly WriteBillingMirror $writer,
        private readonly WorkspaceScope $scope,
        private readonly Seats $seats,
        private readonly AuditLog $audit,
    ) {}

    /**
     * The key ventPay sees for the change to $quantity as the ($changes + 1)th confirmed one on this subscription
     * (a workspace that subscribes again starts a new subscription: its keys never meet the old one's).
     */
    public static function key(string $workspaceId, string $subscriptionId, int $quantity, int $changes): string
    {
        return 'venttask-seats-'.hash('sha256', $workspaceId.'|'.$subscriptionId.'|'.$quantity.'|'.$changes);
    }

    /**
     * After an entitlement read-back: whether the subscription runs on a per-seat plan and ventPay's quantity is not
     * the billable seats — counted now, with the plan and guest allowance the read-back just stored. If so, a sync is
     * queued (debounced, unique). This is what heals a missed membership event, a lost PATCH answer, a join during
     * `incomplete`, a plan change, and the Free-to-Team step with guests.
     */
    public function reconcile(string $workspaceId): bool
    {
        if (config('venttask.drivers.billing') !== 'ventpay') {
            return false;
        }
        $mirror = $this->mirror->find($workspaceId);
        if ($mirror === null || ($mirror['subscription_id'] ?? null) === null
            || ! in_array($mirror['subscription_state'], self::RUNNING, true)
            || ! in_array($mirror['plan'], self::perSeatPlans(), true)
            || ! BillingMirror::usable($mirror)) {
            return false;
        }
        $target = $this->billableSeats($workspaceId);
        if ($mirror['seats_quantity'] === $target
            || ($mirror['seats_deferred_until'] !== null && $mirror['seats_deferred_until']->isFuture()) // ventPay said 409: nothing before it ends
            || self::refused($mirror, $target)) { // ventPay said no to exactly this, and nothing it rested on has changed
            return false;
        }
        SyncSeatQuantityJob::dispatch($workspaceId)->delay((int) config('venttask.ventpay.seats.debounce_seconds', 60))->afterCommit();

        return true;
    }

    /**
     * Whether ventPay already refused exactly this: the fingerprint of subscription + plan version + plan + target.
     *
     * @param  array{subscription_id: string|null, plan_version_id: string|null, plan: string|null, seats_refusal: string|null, seats_refusal_at: CarbonImmutable|null}  $mirror
     */
    private static function refused(array $mirror, int $target): bool
    {
        return $mirror['seats_refusal'] !== null
            && $mirror['seats_refusal_at'] !== null
            && $mirror['seats_refusal_at']->greaterThan(now()->subHours((int) config('venttask.ventpay.seats.refusal_hours', 24)))
            && hash_equals($mirror['seats_refusal'], hash('sha256', ($mirror['subscription_id'] ?? '').'|'.($mirror['plan_version_id'] ?? '').'|'.($mirror['plan'] ?? '').'|'.$target));
    }

    /** @return list<string> the plan slugs priced per seat */
    public static function perSeatPlans(): array
    {
        return array_values(array_map('strval', (array) config('venttask.ventpay.seats.plans', [])));
    }

    /** @throws VentPayUnavailable ventPay did not answer — the job retries, with the same key */
    public function handle(string $workspaceId): SeatSyncOutcome
    {
        if (config('venttask.drivers.billing') !== 'ventpay' || ! $this->writer->workspaceLive($workspaceId)) {
            return SeatSyncOutcome::Skipped;
        }
        $mirror = $this->mirror->find($workspaceId);
        if (! in_array($mirror['plan'] ?? null, self::perSeatPlans(), true)) {
            Log::info('billing.seat_sync_skipped', ['event' => 'billing.seat_sync_skipped', 'workspace_id' => $workspaceId, 'reason' => 'plan_not_per_seat']);

            return SeatSyncOutcome::Skipped;
        }

        return $this->push($workspaceId, $this->billableSeats($workspaceId), null);
    }

    /**
     * The billable seats right now (at least one), counted inside the workspace's scope.
     */
    public function billableSeats(string $workspaceId): int
    {
        $context = BillingMirror::context($workspaceId);

        return max(1, (int) $this->scope->run($context, fn (): int => $this->seats->of($context)['used']));
    }

    /**
     * Makes ventPay's quantity $seats on the running subscription. $key: null derives it (see key()); the
     * Billing contract passes its caller's.
     *
     * @throws VentPayUnavailable
     */
    public function push(string $workspaceId, int $seats, ?string $key): SeatSyncOutcome
    {
        $seats = max(1, $seats);
        $mirror = $this->mirror->find($workspaceId);
        $subscription = $mirror['subscription_id'] ?? null;
        if ($subscription === null || ! in_array($mirror['subscription_state'] ?? null, self::RUNNING, true)) {
            Log::info('billing.seat_change_skipped', ['event' => 'billing.seat_change_skipped', 'workspace_id' => $workspaceId, 'seats' => $seats, 'reason' => 'no_running_subscription']);

            return SeatSyncOutcome::Skipped;
        }
        if (($mirror['seats_quantity'] ?? null) === $seats) {
            return SeatSyncOutcome::InSync;
        }
        if ($key === null) { // the automatic path respects what ventPay said; a caller with its own key asked on purpose
            if ($mirror['seats_deferred_until'] !== null && $mirror['seats_deferred_until']->isFuture()) {
                return SeatSyncOutcome::Deferred;
            }
            if (self::refused($mirror, $seats)) {
                return SeatSyncOutcome::Refused;
            }
        }
        $changes = $mirror['seats_changes']; // the key's sequence; read once, the increment below is atomic

        try {
            $recorded = $this->client->changeQuantity($subscription, $seats, $key ?? self::key($workspaceId, $subscription, $seats, $changes));
        } catch (VentPayRefused $e) {
            return $this->handleRefusal($workspaceId, $subscription, $seats, $mirror, $e);
        }
        $before = $mirror['seats_quantity'];
        // seats_quantity: only what ventPay answered (null: unknown until the read-back); the counter moves atomically.
        $this->writer->write($workspaceId, ['seats_quantity' => $recorded, 'seats_changes' => new Expression('seats_changes + 1'), 'checked_at' => null, ...self::CLEARED],
            also: fn () => $this->audit->record('billing.seats_changed', $workspaceId, 'workspace', $workspaceId, ['quantity' => $before], $recorded === null ? ['quantity' => null, 'requested' => $seats] : ['quantity' => $recorded], BillingMirror::ACTOR));

        return SeatSyncOutcome::Applied;
    }

    /**
     * The one place a ventPay refusal is handled.
     *
     * @param  array<string, mixed>  $mirror
     *
     * @throws VentPayUnavailable a 401 (the client already forgot the token: the retry asks for a new one)
     */
    private function handleRefusal(string $workspaceId, string $subscription, int $seats, array $mirror, VentPayRefused $e): SeatSyncOutcome
    {
        if ($e->status === 401) {
            throw new VentPayUnavailable('ventPay did not accept the service token.');
        }
        if ($e->status === 422 && $e->problem === 'quantity-unchanged') {
            // ventPay already has it: the mirror was behind. No change happened, so no sequence step.
            $this->writer->write($workspaceId, ['seats_quantity' => $seats, ...self::CLEARED]);

            return SeatSyncOutcome::InSync;
        }
        if ($e->status === 409) {
            // Closed, paused, or the period has not moved on. Remember it: until the window ends neither the reconcile nor the
            // job asks again, and the job leaves ONE delayed successor. One read-back to learn what the subscription is now.
            Log::info('billing.seat_change_deferred', ['event' => 'billing.seat_change_deferred', 'workspace_id' => $workspaceId, 'seats' => $seats, 'problem' => $e->problem]);
            $this->writer->write($workspaceId, ['seats_deferred_until' => now()->addSeconds((int) config('venttask.ventpay.seats.defer_seconds', 900))]);
            RefreshEntitlementsJob::dispatch($workspaceId, $subscription)->afterCommit();

            return SeatSyncOutcome::Deferred;
        }
        // A content 422 (the number does not fit this price): the same request cannot change the answer, so it is remembered by
        // fingerprint for refusal_hours and not resent by a read-back. Anything else (400, 403 scope, 404, other 422) is a
        // set-up or a transient problem: logged and audited, never remembered — the next reconcile asks again.
        Log::warning('billing.seat_change_refused', ['event' => 'billing.seat_change_refused', 'workspace_id' => $workspaceId, 'seats' => $seats, 'status' => $e->status, 'problem' => $e->problem]);
        $remember = $e->status === 422 && in_array($e->problem, self::CONTENT_REFUSALS, true);
        $fingerprint = hash('sha256', $subscription.'|'.($mirror['plan_version_id'] ?? '').'|'.($mirror['plan'] ?? '').'|'.$seats);
        $columns = $remember ? ['seats_refusal' => $fingerprint, 'seats_refusal_code' => mb_substr($e->problem, 0, 100), 'seats_refusal_at' => now()] : [];
        $this->writer->write($workspaceId, $columns,
            also: fn () => $this->audit->record('billing.seats_refused', $workspaceId, 'workspace', $workspaceId, null, ['code' => $e->problem, 'quantity' => $seats], BillingMirror::ACTOR));

        return SeatSyncOutcome::Refused;
    }
}
