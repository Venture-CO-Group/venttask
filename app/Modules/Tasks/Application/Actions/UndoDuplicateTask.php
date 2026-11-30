<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tasks\Domain\UndoConflict;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of "Duplicate" (rule 4): the copy goes to the trash — unless someone changed it since. */
final class UndoDuplicateTask implements Undoable
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly DeleteTask $delete,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->writes->db->transaction(function () use ($payload, $context): void {
            [$task] = $this->writes->find($context, (string) $payload['task_id']);
            if ($task->version !== (int) $payload['version_after']) {
                throw new UndoConflict;
            }
            $this->delete->trash($context, $task->id);
        });
    }
}
