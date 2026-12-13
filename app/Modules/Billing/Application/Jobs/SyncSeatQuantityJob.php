<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Jobs;

use App\Modules\Billing\Application\Actions\SyncSeatQuantity;
use App\Modules\Billing\Domain\SeatSyncOutcome;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * One seat sync of a workspace (SyncSeatQuantity). Dispatched with a delay (`venttask.ventpay.seats.debounce_seconds`)
 * and unique until it starts: the members added in that window are one job, and it counts the seats when it runs,
 * not when it was queued. Retried with backoff for up to 48 hours while ventPay does not answer (same Idempotency-Key —
 * the action derives it from state that only a confirmed change moves); a 409 releases it for a later look.
 */
final class SyncSeatQuantityJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // No $tries: a 409 deferral releases the job on purpose and must not burn attempts; the window below bounds it.
    // The read-back reconcile (RefreshEntitlements) is the safety net if it ever gives up.

    /** Longer than the debounce delay, so the lock outlives the wait; it lifts when the job starts. */
    public int $uniqueFor = 900;

    public function __construct(public readonly string $workspaceId) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    /** Long enough for a paused or just-changed subscription to move on; after it the read-back queues a fresh job. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(48);
    }

    /**
     * One run per workspace at a time (the debounce is the unique lock; this covers a retry meeting a new job).
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->workspaceId))->releaseAfter(60)->expireAfter(300)];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(SyncSeatQuantity $sync): void
    {
        if ($sync->handle($this->workspaceId) === SeatSyncOutcome::Deferred) {
            $this->release((int) config('venttask.ventpay.seats.defer_seconds', 900));
        }
    }
}
