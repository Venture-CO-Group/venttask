<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * spec 23.2 T3 (Figma 138:18792): the assignee of an approval decides — Approve (which also
 * completes it), Request changes or Reject (both keep it open). If-Match (rule 7). The decision is a
 * timeline line ("… approved", with the optional comment) and an Inbox line for the requester (the
 * task's creator), through TaskChanged.
 */
final class DecideApproval
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly TaskView $view,
        private readonly SpawnNextOccurrence $recur,
    ) {}

    public function handle(WorkspaceContext $context, string $taskId, int $expectedVersion, string $decision, ?string $comment): Task
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $expectedVersion, $decision, $comment): Task {
            [$task, $role] = $this->writes->find($context, $taskId);
            // Only the one asked decides — as they would complete it (a commenter may be asked too).
            if ($task->assignee_sub !== $context->sub || ! TaskAccess::canComplete($role, $task, $context)) {
                throw new Forbidden;
            }
            if ($task->version !== $expectedVersion) {
                throw new VersionConflict($this->view->of($task, $role, $context), $task->version);
            }
            if ($task->type !== 'approval') {
                throw TaskRules::notAnApproval();
            }

            $before = ['approval_status' => $task->approval_status];
            $task->approval_status = $decision;
            $completedNow = false;
            if ($decision === 'approved' && $task->completed_at === null) {
                $task->completed_at = now();
                $task->completed_by = $context->sub;
                $completedNow = true;
            } elseif ($decision !== 'approved' && $task->completed_at !== null) {
                $task->completed_at = null; // a decision taken back stays open
                $task->completed_by = null;
            }
            $task->version++;
            $task->save();

            $comment = $comment === null ? null : trim($comment);
            $this->writes->record($context, 'approval', $task->id, $before, ['approval_status' => $decision, ...($comment !== null && $comment !== '' ? ['comment' => $comment] : [])]);
            if ($completedNow) {
                $this->recur->handle($context, $task);
            }

            return $task;
        });
    }
}
