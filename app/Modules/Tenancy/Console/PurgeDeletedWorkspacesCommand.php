<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Application\Actions\PurgeWorkspaces;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** M6.12 (spec 18): daily, the workspaces deleted more than 30 days ago are erased for good. */
final class PurgeDeletedWorkspacesCommand extends Command
{
    protected $signature = 'workspaces:purge-deleted';

    protected $description = 'Erase the workspaces whose 30-day window after deletion has passed (rows, files, search documents)';

    public function handle(PurgeWorkspaces $purge): int
    {
        $this->line('purged '.$purge->due(DB::connection('pgsql_owner'), now()->toDateTimeImmutable()));

        return self::SUCCESS;
    }
}
