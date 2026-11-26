<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Str;

/** A deleted task goes to the trash for 30 days with its subtasks (spec 8.5), with an Undo (rule 4). */
final class DeleteTask
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly UndoTokens $undo,
    ) {}

    public function handle(WorkspaceContext $context, string $taskId): IssuedUndo
    {
        return $this->writes->db->transaction(function () use ($context, $taskId): IssuedUndo {
            $batch = $this->trash($context, $taskId);

            return $this->undo->issue(RestoreTask::class, ['task_id' => $taskId, 'batch' => $batch]);
        });
    }

    /** Moves the task and its live subtasks to the trash; returns the deletion batch (no Undo of its own). */
    public function trash(WorkspaceContext $context, string $taskId): string
    {
        return $this->writes->db->transaction(function () use ($context, $taskId): string {
            [$task, $role] = $this->writes->find($context, $taskId);
            $this->writes->requireEdit($role);

            // The task and every subtask under it that is not already in the trash: one batch.
            $batch = (string) Str::ulid();
            $count = $this->writes->db->update(
                'with recursive tree as (
                     select id from tasks where id = ?
                     union all
                     select t.id from tasks t join tree on t.parent_id = tree.id where t.deleted_at is null
                 )
                 update tasks set deleted_at = now(), deleted_by = ?, deleted_batch = ?
                 where id in (select id from tree) and deleted_at is null',
                [$task->id, $context->sub, $batch],
            );

            $this->writes->record($context, 'deleted', $task->id, ['title' => $task->title], ['batch' => $batch, 'with_subtasks' => $count - 1]);

            return $batch;
        });
    }
}
