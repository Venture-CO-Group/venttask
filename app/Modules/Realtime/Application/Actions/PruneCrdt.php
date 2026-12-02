<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Tasks\Application\Queries\TaskIds;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.10 (ADR-0024) retention, one workspace at a time in its scope (daily):
 * 1. the CRDT rows of a task that no longer exists (purged from the trash) go;
 * 2. a subject whose text changed another way (an import, an erased person's mentions relabelled
 *    — spec 18) or whose epoch is older than 30 days and idle starts a new epoch from the
 *    canonical text, so its old log is a dead epoch;
 * 3. a dead epoch's updates and snapshots go at once; superseded snapshots too; updates a
 *    snapshot covers go after 7 days.
 */
final class PruneCrdt
{
    public const ACTOR = 'system:crdt';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly TaskIds $tasks,
        private readonly CrdtLog $log,
    ) {}

    /** @return list<string> workspaces with any CRDT subject (owner connection) */
    public static function workspaces(ConnectionInterface $owner): array
    {
        return $owner->table('crdt_subjects')->distinct()->pluck('workspace_id')->map(fn ($id): string => trim((string) $id))->all();
    }

    /** @return int rows removed */
    public function workspace(string $workspaceId): int
    {
        $cutoff = now()->subDays(max(1, (int) config('venttask.crdt.retention_days', 7)));
        $maxAge = now()->subDays(max(1, (int) config('venttask.crdt.max_epoch_age_days', 30)));
        $context = WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner');

        $removed = 0;
        $taskSubjects = $this->scope->run($context, fn (): array => $this->db->table('crdt_subjects')->where('subject_type', 'task_description')->pluck('subject_id')->map(fn ($id): string => trim((string) $id))->all());
        foreach (array_chunk($taskSubjects, 1000) as $chunk) {
            $gone = $this->scope->run($context, function () use ($chunk, &$removed): array {
                $gone = array_values(array_diff($chunk, $this->tasks->existing($chunk)));
                if ($gone !== []) {
                    foreach (['crdt_updates', 'crdt_snapshots', 'crdt_subjects'] as $table) {
                        $removed += $this->db->table($table)->where('subject_type', 'task_description')->whereIn('subject_id', $gone)->delete();
                    }
                }

                return $gone;
            });
            // One short transaction per subject: no editor waits for the whole run (re-review S2).
            foreach (array_diff($chunk, $gone) as $id) {
                $this->scope->run($context, fn () => $this->log->expire($context, 'task_description', $id, $maxAge, now()->subHour()));
            }
        }

        return $removed + $this->scope->run($context, function () use ($cutoff): int {
            $removed = $this->db->delete(
                'delete from crdt_updates u using crdt_subjects s
                 where s.subject_type = u.subject_type and s.subject_id = u.subject_id
                   and (u.epoch < s.epoch or (u.seq <= s.snapshot_seq and u.created_at < ?))',
                [$cutoff],
            );
            $removed += $this->db->delete(
                'delete from crdt_snapshots n using crdt_subjects s
                 where s.subject_type = n.subject_type and s.subject_id = n.subject_id
                   and (n.epoch < s.epoch or n.upto_seq < s.snapshot_seq)',
            );

            return $removed;
        });
    }
}
