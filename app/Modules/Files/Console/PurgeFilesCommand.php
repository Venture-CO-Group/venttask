<?php

declare(strict_types=1);

namespace App\Modules\Files\Console;

use App\Modules\Files\Application\Actions\PurgeFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily, before the task trash is emptied (PurgeFiles); with --form-uploads every five minutes:
 * only public-form uploads that never completed (final M6 review, S1).
 */
final class PurgeFilesCommand extends Command
{
    protected $signature = 'files:purge {--days=30} {--form-uploads : only abandoned public-form uploads}';

    protected $description = 'Delete the stored bytes of files that are gone for good';

    public function handle(PurgeFiles $purge): int
    {
        if ($this->option('form-uploads')) {
            $count = $purge->abandonedFormUploads(DB::connection('pgsql_owner'), now()->subSeconds((int) config('venttask.files.presign_seconds') + 300));
            $this->line("purged {$count}");

            return self::SUCCESS;
        }
        $count = $purge->run(DB::connection('pgsql_owner'), now()->subDays((int) $this->option('days')), now()->subDay());
        // M7.2 (c): doc files no page or version refers to any more, 30 days on — removed (their bytes go 30 days later).
        $orphans = $purge->orphanedDocFiles(DB::connection('pgsql_owner'), now()->subDays((int) $this->option('days')));
        $this->line("purged {$count}, removed {$orphans} unreferenced doc files");

        return self::SUCCESS;
    }
}
