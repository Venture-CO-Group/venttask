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
use RuntimeException;

/**
 * M6.12 (spec 18: "after 30 days, erased for good — from Wasabi too"): a deleted workspace's files,
 * search documents, cached data and every tenant row go. Runs on the owner connection (the rows of a
 * deleted workspace are outside every scope). Logs ids only.
 *
 * Point of no return: the purge first sets purge_started_at under the workspace row's lock — the same
 * lock RestoreWorkspace takes — so a restore either finishes before the purge starts (and the purge
 * then refuses a live workspace) or is refused from then on. A purge that stopped half-way (a crash, a
 * failed step) is never restorable; the daily job picks it up again and finishes it. Every step is
 * idempotent; purged_at is written last, only onto a still-deleted row, with one audit row.
 *
 * Kept on purpose:
 *  - audit_logs: append-only for every role (trigger, H15) and without a foreign key to workspaces
 *    "so the trail outlives a deleted workspace"; its own 24-month retention (spec 18) decides.
 *  - the workspaces row as a tombstone (id, org_id, slug, deleted_at, purge_started_at, purged_at; the
 *    name, creator and deleter blanked): the ventSSO organisation stays (owner decision 2026-12-01), and
 *    the tombstone keeps a sign-in or a membership resync from materialising it again.
 */
final class PurgeWorkspaces
{
    /** Tenant tables the purge leaves alone (see above). */
    public const KEEP = ['audit_logs'];

    /** The actor of an operator's immediate purge (audit). */
    public const OPS = 'ops';

    private const BATCH = 5000;

    public function __construct(
        private readonly FileStorage $storage,
        private readonly SearchIndex $search,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Dashboard $dashboard,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * The daily run: every workspace deleted more than 30 days ago, and every purge that started but did
     * not finish. @return int how many were purged
     */
    public function due(ConnectionInterface $owner, DateTimeImmutable $now): int
    {
        $cutoff = $now->modify('-'.DeletedWorkspaces::DAYS.' days')->format(DATE_ATOM);
        $ids = $owner->table('workspaces')->whereNotNull('deleted_at')->whereNull('purged_at')
            ->where(fn ($q) => $q->where('deleted_at', '<=', $cutoff)->orWhereNotNull('purge_started_at'))
            ->orderBy('deleted_at')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += $this->purge($owner, trim((string) $id), 'system:purge') ? 1 : 0;
        }

        return $count;
    }

    /**
     * Ops only (owner decision 2026-12-01; `workspaces:purge {workspace} --now --confirm=<slug> --reason=…`,
     * never over HTTP): deletes the workspace if it is not deleted yet and erases it at once, without the
     * 30-day window. Actor "ops"; the reason and the operator go into both audit rows. False = purged
     * already (idempotent).
     *
     * @param  array{reason: string, operator: string, os_user: string}  $by
     */
    public function deleteAndPurgeNow(ConnectionInterface $owner, string $workspaceId, array $by): bool
    {
        $workspace = $owner->table('workspaces')->where('id', $workspaceId)->first(['id', 'deleted_at', 'purged_at']);
        if ($workspace === null || $workspace->purged_at !== null) {
            return false;
        }
        if ($workspace->deleted_at === null) {
            // The app connection in the workspace's own scope: the mark and its audit row commit together.
            $this->scope->run(WorkspaceContext::scoped(self::OPS, $workspaceId, 'owner'), function () use ($workspaceId, $by): void {
                $this->db->table('workspaces')->where('id', $workspaceId)->whereNull('deleted_at')
                    ->update(['deleted_at' => now(), 'deleted_by' => self::OPS, 'updated_at' => now()]);
                $this->audit->record('workspace.deleted', $workspaceId, 'workspace', $workspaceId, null, ['purge_after' => 'now', ...$by], self::OPS);
            });
            Log::info('workspace_deleted', ['event' => 'workspace_deleted', 'workspace_id' => $workspaceId, 'by' => self::OPS]);
        }

        return $this->purge($owner, $workspaceId, self::OPS, $by);
    }

    /**
     * Erases one deleted workspace now. False when there is nothing to do (unknown, or purged already).
     *
     * @param  array<string, string>  $context  extra audit facts (ops: reason, operator)
     *
     * @throws LogicException when the workspace is not deleted: a live workspace is never purged
     */
    public function purge(ConnectionInterface $owner, string $workspaceId, string $actor, array $context = []): bool
    {
        $orgId = $owner->transaction(function () use ($owner, $workspaceId): ?string {
            $workspace = $owner->table('workspaces')->where('id', $workspaceId)->lockForUpdate()->first(['org_id', 'deleted_at', 'purge_started_at', 'purged_at']);
            if ($workspace === null || $workspace->purged_at !== null) {
                return null;
            }
            if ($workspace->deleted_at === null) {
                throw new LogicException('Only a deleted workspace is purged.');
            }
            if ($workspace->purge_started_at === null) {
                $owner->table('workspaces')->where('id', $workspaceId)->update(['purge_started_at' => now()]);
            }

            return (string) $workspace->org_id;
        });
        if ($orgId === null) {
            return false;
        }
        Log::info('workspace_purge_started', ['event' => 'workspace_purge_started', 'workspace_id' => $workspaceId]);

        // Bytes first: a row without its object is harmless, an object without a row would be lost track of.
        $this->erasePlaced($workspaceId);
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
        // Again after the rows: a job that was running (a thumbnail, an archive, a re-index) may have
        // written an object or a document meanwhile; with its rows gone, nothing writes one any more.
        $this->erasePlaced($workspaceId);
        // ventSSO's guest marks for the organisation (keyed by org and sub) mean nothing without it.
        $owner->table('account_org_guests')->where('org_id', $orgId)->delete();

        // The mark and its audit row commit together (the app connection in the workspace's own scope).
        $this->scope->run(WorkspaceContext::scoped($actor, $workspaceId, 'owner'), function () use ($workspaceId, $rows, $actor, $context): void {
            $marked = $this->db->table('workspaces')->where('id', $workspaceId)->whereNotNull('deleted_at')->whereNull('purged_at')
                ->update(['purged_at' => now(), 'name' => '', 'created_by_sub' => null, 'deleted_by' => null, 'updated_at' => now()]);
            if ($marked !== 1) {
                throw new RuntimeException('The workspace was restored or purged meanwhile; not marked.');
            }
            $this->audit->record('workspace.purged', $workspaceId, 'workspace', $workspaceId, null, ['rows' => $rows, ...$context], $actor);
        });
        Log::info('workspace_purged', ['event' => 'workspace_purged', 'workspace_id' => $workspaceId, 'rows' => $rows]);

        return true;
    }

    /** What lives outside PostgreSQL: the stored objects (every version), the search documents, the cache. */
    private function erasePlaced(string $workspaceId): void
    {
        $this->storage->deleteWorkspace($workspaceId);
        $this->search->deleteWorkspace($workspaceId);
        $this->dashboard->forget($workspaceId);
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
