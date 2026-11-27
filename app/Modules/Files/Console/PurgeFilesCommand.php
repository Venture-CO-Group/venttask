<?php

declare(strict_types=1);

namespace App\Modules\Files\Console;

use App\Modules\Files\Application\Actions\PurgeFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily, before the task trash is emptied (PurgeFiles). */
final class PurgeFilesCommand extends Command
{
    protected $signature = 'files:purge {--days=30}';

    protected $description = 'Delete the stored bytes of files that are gone for good';

    public function handle(PurgeFiles $purge): int
    {
        $count = $purge->run(DB::connection('pgsql_owner'), now()->subDays((int) $this->option('days')), now()->subDay());
        $this->line("purged {$count}");

        return self::SUCCESS;
    }
}
