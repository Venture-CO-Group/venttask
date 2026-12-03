<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Jobs;

use App\Modules\Api\Application\Actions\DeliverWebhooks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One webhook attempt on its own Horizon queue (`webhooks`, ADR-0021). It carries ids only — the body
 * and the secret stay in the database. Retries are the delivery row's schedule, not the queue's
 * (tries = 1); the webhooks:dispatch command picks up anything due that was never queued.
 */
final class SendWebhookDelivery implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** The 5 s request and the database work around it. */
    public int $timeout = 30;

    public function __construct(public readonly string $workspaceId, public readonly string $deliveryId)
    {
        $this->onQueue('webhooks');
    }

    public function handle(DeliverWebhooks $deliver): void
    {
        $deliver->attempt($this->workspaceId, $this->deliveryId);
    }
}
