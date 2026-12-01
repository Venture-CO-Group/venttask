<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Application\Actions\PurgeWorkspaces;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * M6.12, ops only (owner decision 2026-12-01): delete AND erase one workspace at once, without the
 * 30-day window. Refuses unless --now is given and --confirm repeats the workspace's slug exactly.
 * The same purge as the daily job (rows, storage files, search documents); audited with actor "ops".
 * The ventSSO organisation stays. Not reachable over HTTP.
 */
final class PurgeWorkspaceNowCommand extends Command
{
    protected $signature = 'workspaces:purge {workspace : the workspace id (ULID) or slug} {--now : erase at once, without the 30-day window} {--confirm= : the workspace slug, typed again}';

    protected $description = 'Ops: delete and permanently erase one workspace now (rows, files, search documents)';

    public function handle(PurgeWorkspaces $purge): int
    {
        $owner = DB::connection('pgsql_owner');
        $given = (string) $this->argument('workspace');
        $workspace = $owner->table('workspaces')->where('id', strtoupper($given))->orWhere('slug', $given)->first(['id', 'slug', 'purged_at']);
        if ($workspace === null) {
            $this->error('No such workspace.');

            return self::FAILURE;
        }
        $id = trim((string) $workspace->id);
        if (! $this->option('now')) {
            $this->error('Refused: --now is required (this erases the workspace for good).');

            return self::FAILURE;
        }
        if ($this->option('confirm') !== (string) $workspace->slug) {
            $this->error('Refused: --confirm must repeat the workspace slug exactly.');

            return self::FAILURE;
        }
        if ($workspace->purged_at !== null) {
            $this->line("already purged {$id}");

            return self::SUCCESS;
        }

        $purge->deleteAndPurgeNow($owner, $id);
        $this->line("purged {$id}");

        return self::SUCCESS;
    }
}
