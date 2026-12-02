<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Console;

use App\Modules\Realtime\Application\Actions\PruneCrdt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily (M7.10): CRDT retention — compacted and dead-epoch updates after 7 days, the rows of purged tasks. */
final class PruneCrdtCommand extends Command
{
    protected $signature = 'crdt:prune';

    protected $description = 'Drop CRDT updates covered by a snapshot or of a dead epoch (7 days), and those of purged tasks';

    public function handle(PruneCrdt $prune): int
    {
        foreach (PruneCrdt::workspaces(DB::connection('pgsql_owner')) as $workspaceId) {
            $this->line($workspaceId.': '.$prune->workspace($workspaceId));
        }

        return self::SUCCESS;
    }
}
