<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Console;

use App\Modules\Tasks\Application\Actions\ManagePublicBoardLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * M7.9 (security review S2): a regenerated or turned-off public board link stays revoked a few
 * minutes for its Undo (60 s), then goes — with its sealed token copy — even when the project's link
 * is never touched again. Hourly, as the owner role across workspaces; it deletes revoked rows only.
 */
final class PrunePublicBoardLinksCommand extends Command
{
    protected $signature = 'boards:prune';

    protected $description = 'Delete revoked public board links past their Undo window';

    public function handle(): int
    {
        $deleted = DB::connection('pgsql_owner')->table('public_board_links')
            ->whereNotNull('revoked_at')
            ->where('revoked_at', '<', now()->subMinutes(ManagePublicBoardLinks::PRUNE_AFTER_MINUTES))
            ->delete();
        $this->line("deleted: {$deleted}");

        return self::SUCCESS;
    }
}
