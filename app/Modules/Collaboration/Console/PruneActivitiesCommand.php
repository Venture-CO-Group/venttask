<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention (spec 18, H33): a task's activity lines live 24 months. The table is append-only for
 * the app role, so this runs as the owner, across workspaces.
 */
final class PruneActivitiesCommand extends Command
{
    public const MONTHS = 24;

    protected $signature = 'activities:prune';

    protected $description = 'Delete task activity lines older than 24 months';

    public function handle(): int
    {
        $deleted = DB::connection('pgsql_owner')->table('activities')->where('created_at', '<', now()->subMonths(self::MONTHS))->delete();
        $this->line("activities: {$deleted} deleted");

        return self::SUCCESS;
    }
}
