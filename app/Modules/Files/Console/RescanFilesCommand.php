<?php

declare(strict_types=1);

namespace App\Modules\Files\Console;

use App\Modules\Files\Application\Jobs\ScanFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Hourly: files that could not be scanned (ventSec unreachable) are tried again, for a day. */
final class RescanFilesCommand extends Command
{
    protected $signature = 'files:rescan';

    protected $description = 'Scan again the files that are still unscanned';

    public function handle(): int
    {
        $rows = DB::connection('pgsql_owner')->table('files')
            ->where('upload_status', 'complete')->where('scan_status', 'unscanned')->whereNull('deleted_at')
            ->where('scan_attempts', '<', 24)
            ->whereNotIn('workspace_id', DB::connection('pgsql_owner')->table('workspaces')->whereNotNull('deleted_at')->select('id')) // M6.12: not a deleted workspace's
            ->limit(1000)->get(['id', 'workspace_id']);
        foreach ($rows as $row) {
            ScanFile::dispatch((string) $row->workspace_id, (string) $row->id);
        }
        $this->line("queued {$rows->count()}");

        return self::SUCCESS;
    }
}
