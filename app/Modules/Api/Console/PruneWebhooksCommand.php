<?php

declare(strict_types=1);

namespace App\Modules\Api\Console;

use App\Modules\Api\Application\Actions\DeliverWebhooks;
use App\Modules\Api\Application\Actions\WebhookEndpointGuard;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily (ADR-0021): payloads go after 7 days (a delivery can no longer be resent), log rows after 30,
 * deleted endpoints after a day (their Undo is long over). Then the sweeps nothing else triggers on a
 * quiet endpoint: 3 days of failures → off; a creator who is no longer an owner or admin → off.
 */
final class PruneWebhooksCommand extends Command
{
    public const PAYLOAD_DAYS = 7;

    public const LOG_DAYS = 30;

    protected $signature = 'webhooks:prune';

    protected $description = 'Drop old webhook payloads and log rows; switch off failing or orphaned endpoints';

    public function handle(WorkspaceScope $scope, DeliverWebhooks $deliver, WebhookEndpointGuard $guard): int
    {
        $owner = DB::connection('pgsql_owner');
        $payloads = $owner->table('webhook_deliveries')->whereNotNull('payload')->where('created_at', '<', now()->subDays(self::PAYLOAD_DAYS))
            ->update(['payload' => null, 'next_attempt_at' => null, 'status' => DB::raw("case when status in ('pending', 'retrying') then 'failed' else status end"), 'updated_at' => now()]);
        $rows = $owner->table('webhook_deliveries')->where('created_at', '<', now()->subDays(self::LOG_DAYS))->delete();
        $endpoints = $owner->table('webhook_endpoints')->whereNotNull('deleted_at')->where('deleted_at', '<', now()->subDay())->delete();
        // ADR-0021: after the 24-hour overlap the old secret is gone for good.
        $owner->table('webhook_endpoints')->whereNotNull('previous_until')->where('previous_until', '<', now())
            ->update(['previous_secret_sealed' => null, 'previous_until' => null]);

        $live = $owner->table('webhook_endpoints')->whereNull('deleted_at')->whereNull('disabled_at')->get(['id', 'workspace_id'])
            ->groupBy(fn (object $e): string => trim((string) $e->workspace_id));
        $off = 0;
        foreach ($live as $workspaceId => $ids) {
            $scope->run(WorkspaceContext::scoped(WebhookEndpointGuard::ACTOR, (string) $workspaceId, 'owner'), function () use ($ids, $deliver, $guard, &$off): void {
                foreach ($ids as $row) {
                    $endpoint = DB::table('webhook_endpoints')->where('id', $row->id)->whereNull('disabled_at')->lockForUpdate()->first();
                    if ($endpoint === null) {
                        continue;
                    }
                    if ($guard->creatorRole($endpoint) === null) {
                        $guard->disable($endpoint, is_string($endpoint->created_by) ? 'creator_lost_access' : 'creator_erased');
                        $off++;

                        continue;
                    }
                    $deliver->disableIfFailing((string) $endpoint->id);
                }
            });
        }
        $this->line("webhooks: {$payloads} payloads dropped, {$rows} log rows and {$endpoints} deleted endpoints removed, {$off} endpoints switched off");

        return self::SUCCESS;
    }
}
