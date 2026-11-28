<?php

declare(strict_types=1);

namespace App\Modules\Import\Console;

use App\Modules\Import\Application\Actions\ImportRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily: uploaded sources after the undo window, logs after 90 days, idle drafts after 30 (GDPR). */
final class PruneImportsCommand extends Command
{
    protected $signature = 'imports:prune';

    protected $description = 'Delete import sources, logs and idle drafts past their retention';

    public function handle(ImportRetention $retention): int
    {
        $this->line((string) json_encode($retention->prune(DB::connection('pgsql_owner'))));

        return self::SUCCESS;
    }
}
