<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * M6.10 (Figma 155:26137, dev note 4 of 155:26242): "Stop it & start here" — my one timer runs in
 * another workspace of mine; it stops there (booked, audited in that workspace by me as its
 * member) and starts on this task, in one step. The toast tells me how long it ran and in which of
 * my workspaces; its Undo takes the new timer away and lets the old one run on from where it was.
 */
final class TakeOverTimer implements Undoable
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TrackTime $track,
        private readonly AsMember $asMember,
        private readonly UndoTokens $undo,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @return array{entry: array<string, mixed>, stopped: array{minutes: int, workspace: string}|null, undo: IssuedUndo|null}
     */
    public function handle(WorkspaceContext $context, string $taskId): array
    {
        // Closing review I2: may I start here at all? Asked before the timer elsewhere is touched.
        $this->track->assertMayLog($context, $taskId);
        $where = $this->db->selectOne('select * from venttask_running_timer(?)', [$context->sub]);
        $elsewhere = $where !== null && trim((string) $where->workspace_id) !== $context->workspaceId;
        $stopped = null;
        if ($elsewhere) {
            $result = $this->track->stopMine($context->sub);
            if ($result['stopped'] && $result['workspace_id'] !== null && $result['minutes'] !== null) {
                $stopped = ['minutes' => $result['minutes'], 'workspace' => $this->workspaceName($context->sub, $result['workspace_id'])];
            }
        }
        $entry = $this->track->start($context, $taskId);
        $undo = $stopped === null ? null : $this->undo->issue(self::class, [
            'new_id' => (string) $entry['id'],
            'old_id' => trim((string) $where->id),
            'old_workspace_id' => trim((string) $where->workspace_id),
        ]);

        return ['entry' => $entry, 'stopped' => $stopped, 'undo' => $undo];
    }

    /** The new timer goes; the one it replaced runs on (unless another timer runs by now). */
    public function undo(array $payload, WorkspaceContext $context): void
    {
        $sub = $context->sub;
        $this->db->transaction(function () use ($payload, $context, $sub): void {
            $row = $this->db->table('time_entries')->where('id', (string) $payload['new_id'])->where('sub', $sub)->lockForUpdate()->first();
            if ($row !== null) {
                $this->db->table('time_entries')->where('id', $row->id)->delete();
                $this->audit->record('time.deleted', $context->workspaceId, 'task', trim((string) $row->task_id), ['entry_id' => trim((string) $row->id)], null, $sub);
            }
        });
        $this->asMember->run($sub, (string) $payload['old_workspace_id'], function (WorkspaceContext $there) use ($payload, $sub): void {
            try {
                $this->db->transaction(function () use ($payload, $sub, $there): void {
                    $resumed = $this->db->table('time_entries')->where('id', (string) $payload['old_id'])->where('sub', $sub)->where('source', 'timer')->whereNotNull('ended_at')
                        ->update(['ended_at' => null, 'minutes' => null, 'updated_at' => now()]);
                    if ($resumed > 0) {
                        $task = $this->db->table('time_entries')->where('id', (string) $payload['old_id'])->value('task_id');
                        $this->audit->record('time.resumed', $there->workspaceId, 'task', trim((string) $task), null, ['entry_id' => (string) $payload['old_id']], $sub);
                    }
                });
            } catch (UniqueConstraintViolationException) {
                // Another timer of mine runs by now: the old one stays stopped (its time is booked).
            }
        });
    }

    private function workspaceName(string $sub, string $workspaceId): string
    {
        return (string) ($this->asMember->run($sub, $workspaceId, fn (WorkspaceContext $there): ?string => $this->db->table('workspaces')->where('id', $there->workspaceId)->value('name')) ?? '');
    }
}
