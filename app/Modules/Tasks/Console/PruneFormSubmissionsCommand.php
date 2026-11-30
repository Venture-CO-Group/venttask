<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * M6.6 E3 retention (PHASE.md M6.6 B): a form response keeps the submitter's name and e-mail while
 * its task lives (they go with the task when the trash is purged); after the retention period
 * (venttask.forms.retention_days, 12 months — H58) they are cleared — the response and its task stay.
 * Runs as the owner role across workspaces: it only ever blanks those two columns.
 */
final class PruneFormSubmissionsCommand extends Command
{
    protected $signature = 'forms:prune';

    protected $description = 'Clear submitter names and e-mails from form responses past the retention period';

    public function handle(): int
    {
        $cleared = DB::connection('pgsql_owner')->table('form_submissions')
            ->where('created_at', '<', now()->subDays((int) config('venttask.forms.retention_days')))
            ->where(fn ($q) => $q->whereNotNull('submitter_email')->orWhereNotNull('submitter_name'))
            ->update(['submitter_email' => null, 'submitter_name' => null]);
        $this->line("cleared: {$cleared}");

        return self::SUCCESS;
    }
}
