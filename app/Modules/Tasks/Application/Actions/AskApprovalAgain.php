<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.10 (Figma 153:25790 "Ask again"): after "changes requested" or a rejection the requester (the
 * task's creator, at least a commenter) or an editor asks for the decision again — the approval is
 * waiting once more, the old decision's details go, and the one asked hears it in the Inbox (as when
 * it was first assigned). The one asked does not ask themself. If-Match (rule 7).
 */
final class AskApprovalAgain
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly TaskView $view,
    ) {}

    public function handle(WorkspaceContext $context, string $taskId, int $expectedVersion): Task
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $expectedVersion): Task {
            [$task, $role] = $this->writes->find($context, $taskId);
            $requester = $task->created_by === $context->sub && $role->canComment();
            if (in_array($context->sub, $task->assignees(), true) || ! ($requester || $role->canEditTasks())) {
                throw new Forbidden;
            }
            if ($task->version !== $expectedVersion) {
                throw new VersionConflict($this->view->of($task, $role, $context), $task->version);
            }
            if ($task->type !== 'approval') {
                throw TaskRules::notAnApproval();
            }
            if (! in_array($task->approval_status, ['changes_requested', 'rejected'], true)) {
                throw TaskRules::approvalNotDecided();
            }

            $before = $task->approval_status;
            $task->approval_status = 'pending';
            $task->approval_decided_by = null;
            $task->approval_decided_at = null;
            $task->approval_comment = null;
            $task->version++;
            $task->save();
            $this->writes->record($context, 'approval_asked', $task->id, ['approval_status' => $before], ['approval_status' => 'pending']);

            return $task;
        });
    }
}
