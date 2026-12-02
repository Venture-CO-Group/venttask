<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Console;

use App\Modules\Collaboration\Application\Actions\PurgeDeletedDocs;
use App\Modules\Collaboration\Application\Queries\DocPages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily (H57 7): project doc pages deleted more than 30 days ago are removed for good. */
final class PurgeDeletedDocsCommand extends Command
{
    protected $signature = 'docs:purge';

    protected $description = 'Remove project doc pages deleted more than 30 days ago (with their versions)';

    public function handle(PurgeDeletedDocs $purge): int
    {
        $cutoff = now()->subDays(DocPages::RETENTION_DAYS);
        foreach (PurgeDeletedDocs::workspacesDue(DB::connection('pgsql_owner'), $cutoff) as $workspaceId) {
            $this->line($workspaceId.': '.$purge->workspace($workspaceId, $cutoff));
        }

        return self::SUCCESS;
    }
}
