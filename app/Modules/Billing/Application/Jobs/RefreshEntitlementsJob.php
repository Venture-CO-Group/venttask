<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Jobs;

use App\Modules\Billing\Application\Actions\RefreshEntitlements;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One read-back of a workspace's entitlements from ventPay (RefreshEntitlements), at most one queued
 * per workspace at a time; the lock lifts when the job starts, so an event that lands during a
 * read-back queues the next one instead of being swallowed. Retried with backoff when ventPay does
 * not answer; the scope is the billing actor's in that one workspace (set by the action, not by the
 * dispatcher).
 */
final class RefreshEntitlementsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $uniqueFor = 120;

    public function __construct(public readonly string $workspaceId, public readonly ?string $subscriptionHint = null) {}

    public function uniqueId(): string
    {
        return $this->workspaceId.'|'.($this->subscriptionHint ?? '');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(RefreshEntitlements $refresh): void
    {
        $refresh->handle($this->workspaceId, $this->subscriptionHint);
    }
}
