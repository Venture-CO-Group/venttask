<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Tasks\Application\Queries\TaskIds;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.10 (ADR-0024) retention, one workspace at a time in its scope: updates a snapshot covers and
 * those of a dead epoch go after N days (7), and so do superseded snapshots; the CRDT rows of a
 * task that no longer exists (purged from the trash) go at once.
 */
final class PruneCrdt
{
    public const ACTOR = 'system:crdt';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly TaskIds $tasks,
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

        return $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($cutoff): int {
            $removed = 0;
            $taskSubjects = $this->db->table('crdt_subjects')->where('subject_type', 'task_description')->pluck('subject_id')->map(fn ($id): string => trim((string) $id))->all();
            foreach (array_chunk($taskSubjects, 1000) as $chunk) {
                $gone = array_values(array_diff($chunk, $this->tasks->existing($chunk)));
                if ($gone !== []) {
                    foreach (['crdt_updates', 'crdt_snapshots', 'crdt_subjects'] as $table) {
                        $removed += $this->db->table($table)->where('subject_type', 'task_description')->whereIn('subject_id', $gone)->delete();
                    }
                }
            }
            $removed += $this->db->delete(
                'delete from crdt_updates u using crdt_subjects s
                 where s.subject_type = u.subject_type and s.subject_id = u.subject_id and u.created_at < ?
                   and (u.epoch < s.epoch or u.seq <= s.snapshot_seq)',
                [$cutoff],
            );
            $removed += $this->db->delete(
                'delete from crdt_snapshots n using crdt_subjects s
                 where s.subject_type = n.subject_type and s.subject_id = n.subject_id and n.created_at < ?
                   and (n.epoch < s.epoch or n.upto_seq < s.snapshot_seq)',
                [$cutoff],
            );

            return $removed;
        });
    }
}
