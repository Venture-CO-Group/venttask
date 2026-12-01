<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use App\Modules\Tasks\Application\Queries\Dashboard;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * M6.12 (spec 18: "after 30 days, erased for good — from Wasabi too"): a deleted workspace's files,
 * search documents, cached data and every tenant row go. Runs on the owner connection (the rows of a
 * deleted workspace are outside every scope). Idempotent and resumable: each step can run again, and
 * the workspace is marked purged only when all of them are done — a crash half-way is finished by the
 * next run. Logs ids only.
 *
 * Kept on purpose:
 *  - audit_logs: append-only for every role (trigger, H15) and without a foreign key to workspaces
 *    "so the trail outlives a deleted workspace"; its own 24-month retention (spec 18) decides.
 *  - the workspaces row as a tombstone (id, org_id, slug, deleted_*, purged_at; the name blanked): the
 *    ventSSO organisation stays (owner decision 2026-12-01), and the tombstone keeps a sign-in or a
 *    membership resync from materialising it again as a new, empty workspace.
 */
final class PurgeWorkspaces
{
    /** Tenant tables the purge leaves alone (see above). */
    public const KEEP = ['audit_logs'];

    private const BATCH = 5000;

    /** The actor of an operator's immediate purge (audit). */
    public const OPS = 'ops';

    public function __construct(
        private readonly FileStorage $storage,
        private readonly SearchIndex $search,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Dashboard $dashboard,
        private readonly ConnectionInterface $db,
    ) {}

    /** The daily run: every workspace deleted more than 30 days ago and not purged yet. @return int how many were purged */
    public function due(ConnectionInterface $owner, DateTimeImmutable $now): int
    {
        $ids = $owner->table('workspaces')->whereNotNull('deleted_at')->whereNull('purged_at')
            ->where('deleted_at', '<=', $now->modify('-'.DeletedWorkspaces::DAYS.' days')->format(DATE_ATOM))
            ->orderBy('deleted_at')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += $this->purge($owner, trim((string) $id), 'system:purge') ? 1 : 0;
        }

        return $count;
    }

    /**
     * Ops only (owner decision 2026-12-01; `workspaces:purge {workspace} --now --confirm=<slug>`, never
     * over HTTP): deletes the workspace if it is not deleted yet and erases it at once, without the
     * 30-day window. The actor of both audit rows is "ops". False = purged already (idempotent).
     */
    public function deleteAndPurgeNow(ConnectionInterface $owner, string $workspaceId): bool
    {
        $workspace = $owner->table('workspaces')->where('id', $workspaceId)->first(['id', 'deleted_at', 'purged_at']);
        if ($workspace === null || $workspace->purged_at !== null) {
            return false;
        }
        if ($workspace->deleted_at === null) {
            // The app connection in the workspace's own scope: the mark and its audit row commit together.
            $this->scope->run(WorkspaceContext::scoped(self::OPS, $workspaceId, 'owner'), function () use ($workspaceId): void {
                $this->db->table('workspaces')->where('id', $workspaceId)->whereNull('deleted_at')
                    ->update(['deleted_at' => now(), 'deleted_by' => self::OPS, 'updated_at' => now()]);
                $this->audit->record('workspace.deleted', $workspaceId, 'workspace', $workspaceId, null, ['purge_after' => 'now'], self::OPS);
            });
            Log::info('workspace_deleted', ['event' => 'workspace_deleted', 'workspace_id' => $workspaceId, 'by' => self::OPS]);
        }

        return $this->purge($owner, $workspaceId, self::OPS);
    }

    /**
     * Erases one deleted workspace now. False when there is nothing to do (unknown, or purged already).
     *
     * @throws LogicException when the workspace is not deleted: a live workspace is never purged
     */
    public function purge(ConnectionInterface $owner, string $workspaceId, string $actor): bool
    {
        $workspace = $owner->table('workspaces')->where('id', $workspaceId)->first(['id', 'deleted_at', 'purged_at']);
        if ($workspace === null || $workspace->purged_at !== null) {
            return false;
        }
        if ($workspace->deleted_at === null) {
            throw new LogicException('Only a deleted workspace is purged.');
        }
        Log::info('workspace_purge_started', ['event' => 'workspace_purge_started', 'workspace_id' => $workspaceId]);

        // Bytes first: a row without its object is harmless, an object without a row would be lost track of.
        $this->storage->deleteWorkspace($workspaceId);
        $this->search->deleteWorkspace($workspaceId);
        $this->dashboard->forget($workspaceId);

        $rows = 0;
        foreach ($this->tenantTables($owner) as $table) {
            // In batches, so a large workspace never holds one long lock; a rerun simply continues.
            do {
                $deleted = $owner->delete(
                    "delete from {$table} where ctid in (select ctid from {$table} where workspace_id = ? limit ".self::BATCH.')',
                    [$workspaceId],
                );
                $rows += $deleted;
            } while ($deleted === self::BATCH);
        }

        // The mark and its audit row commit together (the app connection in the workspace's own scope).
        $this->scope->run(WorkspaceContext::scoped($actor, $workspaceId, 'owner'), function () use ($workspaceId, $rows, $actor): void {
            $this->db->table('workspaces')->where('id', $workspaceId)->whereNull('purged_at')->update(['purged_at' => now(), 'name' => '', 'updated_at' => now()]);
            $this->audit->record('workspace.purged', $workspaceId, 'workspace', $workspaceId, null, ['rows' => $rows], $actor);
        });
        Log::info('workspace_purged', ['event' => 'workspace_purged', 'workspace_id' => $workspaceId, 'rows' => $rows]);

        return true;
    }

    /** @return list<string> every base table with a workspace_id column, minus the ones kept */
    private function tenantTables(ConnectionInterface $owner): array
    {
        $tables = array_map(fn (object $row): string => (string) $row->table_name, $owner->select(
            "select c.table_name from information_schema.columns c
             join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE'
             where c.table_schema = 'public' and c.column_name = 'workspace_id'
             order by c.table_name",
        ));

        return array_values(array_filter($tables, fn (string $t): bool => ! in_array($t, self::KEEP, true) && preg_match('/^[a-z_][a-z0-9_]*$/', $t) === 1));
    }
}
