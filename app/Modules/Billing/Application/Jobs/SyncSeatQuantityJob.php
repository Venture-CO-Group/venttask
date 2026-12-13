<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Jobs;

use App\Modules\Billing\Application\Actions\SyncSeatQuantity;
use App\Modules\Billing\Domain\SeatSyncOutcome;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One seat sync of a workspace (SyncSeatQuantity). Dispatched with a delay (`venttask.ventpay.seats.debounce_seconds`)
 * and unique until it starts: the members added in that window are one job, and it counts the seats when it runs,
 * not when it was queued. Retried with backoff while ventPay does not answer (same Idempotency-Key — the action
 * derives it from state that only a confirmed change moves); a 409 releases it for a later look.
 */
final class SyncSeatQuantityJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** Longer than the debounce delay, so the lock outlives the wait; it lifts when the job starts. */
    public int $uniqueFor = 900;

    public function __construct(public readonly string $workspaceId) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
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
