<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Actions;

use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Search\Application\Jobs\IndexChange;
use App\Modules\Tasks\Domain\Events\TaskChanged;

/**
 * Outbox consumer: each committed change of a task (its tree: a move changes who may find the
 * subtasks too), a project (its tasks: visibility, name) or a comment (the task's words) queues
 * a re-index. Nothing is computed here, so the drain stays fast.
 */
final class IndexOnChange
{
    public function handle(TaskChanged|ProjectChanged|CommentChanged $event): void
    {
        if (config('scout.driver') !== 'meilisearch') {
            return;
        }
        match (true) {
            $event instanceof TaskChanged => IndexChange::dispatch($event->workspaceId, treeOf: $event->taskId),
            $event instanceof ProjectChanged => IndexChange::dispatch($event->workspaceId, projectId: $event->projectId),
            $event instanceof CommentChanged => IndexChange::dispatch($event->workspaceId, taskId: $event->taskId),
        };
    }
}
