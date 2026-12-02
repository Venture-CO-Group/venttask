<?php

declare(strict_types=1);

namespace App\Modules\Api\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Figma 167:26622: expired and revoked keys stay listed (dimmed) for 30 days for the audit, then go.
 * Owner role: every workspace's rows, outside any scope (like the other prune commands).
 */
final class PruneApiTokensCommand extends Command
{
    protected $signature = 'api-tokens:prune';

    protected $description = 'Delete API keys that expired or were revoked more than 30 days ago';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('venttask.api.keep_days'));
        $deleted = DB::connection('pgsql_owner')->table('api_tokens')
            ->where(fn ($q) => $q->where('revoked_at', '<', $cutoff)->orWhere('expires_at', '<', $cutoff))
            ->delete();
        $this->line("api_tokens: {$deleted} deleted");

        return self::SUCCESS;
    }
}
