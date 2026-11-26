<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\UndoExpired;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** Brings a task and the subtasks deleted with it back — the Undo of DeleteTask and the trash's Restore. */
final class RestoreTask implements Undoable
{
    public function __construct(private readonly TaskWrites $writes) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->handle($context, (string) $payload['task_id'], (string) $payload['batch']);
    }

    /** @param  string|null  $batch  the Undo's own deletion: a later deletion of the same task is not undone by an old token */
    public function handle(WorkspaceContext $context, string $taskId, ?string $batch = null): Task
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $batch): Task {
            [$task, $role] = $this->writes->find($context, $taskId, trashed: true);
            if ($batch !== null && $task->deleted_batch !== $batch) {
                throw new UndoExpired;
            }
            $this->writes->requireEdit($role);
            if ($task->parent_id !== null && Task::onlyTrashed()->whereKey($task->parent_id)->exists()) {
                throw TaskRules::parentDeleted();
            }

            $this->writes->db->table('tasks')->where('deleted_batch', $task->deleted_batch)
                ->update(['deleted_at' => null, 'deleted_by' => null, 'deleted_batch' => null]);
            $this->writes->record($context, 'restored', $task->id, null, ['title' => $task->title]);

            return $task->refresh();
        });
    }
}
