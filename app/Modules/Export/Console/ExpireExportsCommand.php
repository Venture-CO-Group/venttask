<?php

declare(strict_types=1);

namespace App\Modules\Export\Console;

use App\Modules\Export\Application\Actions\WorkspaceExports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily: workspace archives older than a week leave the storage (spec 11.6). */
final class ExpireExportsCommand extends Command
{
    protected $signature = 'exports:expire';

    protected $description = 'Delete workspace export archives past their week';

    public function handle(WorkspaceExports $exports): int
    {
        $this->line('expired: '.$exports->expire(DB::connection('pgsql_owner')));

        return self::SUCCESS;
    }
}
