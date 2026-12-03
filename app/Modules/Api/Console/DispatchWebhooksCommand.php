<?php

declare(strict_types=1);

namespace App\Modules\Api\Console;

use App\Modules\Api\Application\Jobs\SendWebhookDelivery;
use App\Modules\Api\Domain\Contracts\WebhookTransport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Every minute (ADR-0021): queues each delivery whose next attempt is due — a retry on its schedule,
 * or one whose immediate job was lost — onto the `webhooks` queue. Runs as the owner role (every
 * workspace at once, ids only); the job itself works in its workspace's scope. Nothing while
 * WEBHOOKS_LIVE is off, nothing for a deleted workspace or an endpoint that is off.
 */
final class DispatchWebhooksCommand extends Command
{
    private const BATCH = 500;

    protected $signature = 'webhooks:dispatch';

    protected $description = 'Queue the webhook deliveries that are due';

    public function handle(WebhookTransport $transport): int
    {
        if (! $transport->available()) {
            $this->line('webhooks: egress off (WEBHOOKS_LIVE=false), nothing queued');

            return self::SUCCESS;
        }
        $due = DB::connection('pgsql_owner')->select(
            'select d.id, d.workspace_id from webhook_deliveries d
             join webhook_endpoints e on e.id = d.endpoint_id
             join workspaces w on w.id = d.workspace_id
             where d.next_attempt_at <= now() and d.status in (\'pending\', \'retrying\') and d.payload is not null
               and (d.leased_until is null or d.leased_until < now())
               and (d.event_type = \'ping\' or (e.active and e.disabled_at is null)) and e.deleted_at is null and w.deleted_at is null
             order by d.next_attempt_at limit '.self::BATCH,
        );
        foreach ($due as $row) {
            SendWebhookDelivery::dispatch(trim((string) $row->workspace_id), (string) $row->id);
        }
        $this->line('webhooks: '.count($due).' queued');

        return self::SUCCESS;
    }
}
