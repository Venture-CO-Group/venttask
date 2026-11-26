<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Console;

use App\Modules\Tasks\Application\Actions\PurgeTrash;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily: empties the 30-day trash, one workspace at a time, each in its own scope and transaction. */
final class PurgeTrashCommand extends Command
{
    protected $signature = 'tasks:purge-trash {--days=30}';

    protected $description = 'Permanently delete tasks and projects that have been in the trash for 30 days';

    public function handle(PurgeTrash $purge): int
    {
        $cutoff = now()->subDays((int) $this->option('days'));
        foreach (PurgeTrash::workspacesWithExpiredTrash(DB::connection('pgsql_owner'), $cutoff) as $workspaceId) {
            $counts = $purge->workspace($workspaceId, $cutoff);
            $this->line("{$workspaceId}: ".json_encode($counts));
        }

        return self::SUCCESS;
    }
}
