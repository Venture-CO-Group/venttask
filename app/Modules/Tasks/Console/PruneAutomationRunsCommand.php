<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily (ADR-0022): automation runs are kept 30 days; older rows go (every workspace, owner role). */
final class PruneAutomationRunsCommand extends Command
{
    public const RETENTION_DAYS = 30;

    protected $signature = 'automations:prune';

    protected $description = 'Delete automation runs older than 30 days';

    public function handle(): int
    {
        $deleted = 0;
        do {
            $batch = DB::connection('pgsql_owner')->delete(
                'delete from automation_runs where id in (select id from automation_runs where created_at < ? limit 5000)',
                [now()->subDays(self::RETENTION_DAYS)],
            );
            $deleted += $batch;
        } while ($batch > 0);
        $this->line("automations: {$deleted} runs pruned");

        return self::SUCCESS;
    }
}
