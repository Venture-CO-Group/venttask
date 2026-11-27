<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Console;

use App\Modules\Collaboration\Application\Actions\PurgeDeletedComments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily: the words of comments deleted 30 days ago are dropped (their place stays). */
final class PurgeDeletedCommentsCommand extends Command
{
    protected $signature = 'comments:purge {--days=30}';

    protected $description = 'Drop the body of comments deleted more than 30 days ago';

    public function handle(PurgeDeletedComments $purge): int
    {
        $cutoff = now()->subDays((int) $this->option('days'));
        foreach (PurgeDeletedComments::workspacesDue(DB::connection('pgsql_owner'), $cutoff) as $workspaceId) {
            $this->line($workspaceId.': '.$purge->workspace($workspaceId, $cutoff));
        }

        return self::SUCCESS;
    }
}
