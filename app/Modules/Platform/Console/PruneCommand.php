<?php

declare(strict_types=1);

namespace App\Modules\Platform\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for the M0.6 primitives (spec 18). Runs as the owner role: undo tokens of every
 * workspace must be reachable, which the RLS-bound app role cannot do outside a scope.
 */
final class PruneCommand extends Command
{
    protected $signature = 'platform:prune';

    protected $description = 'Delete expired idempotency keys and undo tokens, delivered outbox rows and old consumer markers';

    public function handle(): int
    {
        $owner = DB::connection('pgsql_owner');

        $counts = [
            'idempotency_keys' => $owner->table('idempotency_keys')->where('expires_at', '<', now())->delete(),
            // Undo payloads can hold a snapshot of deleted data: keep them a day past expiry at most.
            'undo_tokens' => $owner->table('undo_tokens')->where('expires_at', '<', now()->subDay())->delete(),
            'outbox' => $owner->table('outbox')->whereNotNull('dispatched_at')->where('dispatched_at', '<', now()->subDays(7))->delete(),
            'processed_events' => $owner->table('processed_events')->where('processed_at', '<', now()->subDays(30))->delete(),
        ];

        foreach ($counts as $table => $deleted) {
            $this->line("{$table}: {$deleted} deleted");
        }

        return self::SUCCESS;
    }
}
