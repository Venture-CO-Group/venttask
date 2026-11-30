<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * M6.9 retention (final M6 review, S8): ai_requests rows carry no content, but say who asked and
 * when; after venttask.ai.retention_months (13 — a full year of quota and cost questions) they are
 * deleted. Runs as the owner role across workspaces: it only ever deletes old rows of this table.
 */
final class PruneAssistantRequestsCommand extends Command
{
    protected $signature = 'assistant:prune';

    protected $description = 'Delete AI assistant request rows past the retention period';

    public function handle(): int
    {
        $deleted = DB::connection('pgsql_owner')->table('ai_requests')
            ->where('created_at', '<', now()->subMonths(max(1, (int) config('venttask.ai.retention_months', 13))))
            ->delete();
        $this->line("deleted: {$deleted}");

        return self::SUCCESS;
    }
}
