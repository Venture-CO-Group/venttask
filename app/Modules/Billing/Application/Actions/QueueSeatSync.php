<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Actions;

use App\Modules\Billing\Application\Jobs\SyncSeatQuantityJob;
use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use App\Modules\Tenancy\Domain\Events\MembershipChanged;

/**
 * The membership events that can change the billable seats (Seats): someone joins, leaves, or crosses the
 * guest line. Each queues one SyncSeatQuantityJob, delayed and unique, so a burst is one call to ventPay.
 * Nothing is queued without the ventPay driver or without a subscription to change; the job decides the rest
 * (plan, state, whether the number actually moved). Admin <-> member and owner changes cost nothing here.
 */
final class QueueSeatSync
{
    public function __construct(private readonly BillingMirror $mirror) {}

    public function joined(MemberJoined $event): void
    {
        $this->queue($event->workspaceId);
    }

    public function left(MemberLeft $event): void
    {
        $this->queue($event->workspaceId);
    }

    /** The ventSSO sync added someone, or an erased account left. */
    public function changed(MembershipChanged $event): void
    {
        $this->queue($event->workspaceId);
    }

    public function roleChanged(MemberRoleChanged $event): void
    {
        if ($event->from !== 'guest' && $event->to !== 'guest') {
            return;
        }
        $this->queue($event->workspaceId);
    }

    private function queue(string $workspaceId): void
    {
        if (config('venttask.drivers.billing') !== 'ventpay') {
            return;
        }
        if (($this->mirror->find($workspaceId)['subscription_id'] ?? null) === null) {
            return;
        }
        SyncSeatQuantityJob::dispatch($workspaceId)->delay((int) config('venttask.ventpay.seats.debounce_seconds', 60))->afterCommit();
    }
}
