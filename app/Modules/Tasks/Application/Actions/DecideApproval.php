<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * spec 23.2 T3 (Figma 138:18792, 153:25694): the assignee of an approval decides — Approve (which
 * also completes it), Request changes or Reject (both keep it open). If-Match (rule 7). The decision
 * is a timeline line ("… approved", with the optional comment) and an Inbox line for the requester
 * (the task's creator), through TaskChanged. M6.10: who decided, when and why stay on the task (the
 * row after the decision), and one Undo (60 s, rule 4) puts it back to waiting.
 */
final class DecideApproval
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly TaskView $view,
        private readonly SpawnNextOccurrence $recur,
        private readonly UndoTokens $undo,
    ) {}

    /** @return array{0: Task, 1: IssuedUndo} */
    public function handle(WorkspaceContext $context, string $taskId, int $expectedVersion, string $decision, ?string $comment): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $expectedVersion, $decision, $comment): array {
            [$task, $role] = $this->writes->find($context, $taskId);
            // Only those asked decide — any of its assignees (owner, 2026-12-02), as they would complete it
            // (a commenter may be asked too).
            if (! in_array($context->sub, $task->assignees(), true) || ! TaskAccess::canComplete($role, $task, $context)) {
                throw new Forbidden;
            }
            if ($task->version !== $expectedVersion) {
                throw new VersionConflict($this->view->of($task, $role, $context), $task->version);
            }
            if ($task->type !== 'approval') {
                throw TaskRules::notAnApproval();
            }
            // The first decision counts; the other assignees see it. Who decided may still change it.
            // An approval decided before M6.10 has no decider on record: with several assignees it counts as another's.
            $decider = $task->approval_decided_by;
            if ($task->approval_status !== 'pending' && $decider !== $context->sub && ($decider !== null || count($task->assignees()) > 1)) {
                throw TaskRules::approvalDecidedByOther();
            }

            $before = self::snapshot($task);
            $comment = $comment === null ? null : trim($comment);
            $comment = $comment === '' ? null : $comment;
            $task->approval_status = $decision;
            $task->approval_decided_by = $context->sub;
            $task->approval_decided_at = now();
            $task->approval_comment = $comment;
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

            $this->writes->record($context, 'approval', $task->id, ['approval_status' => $before['approval_status']], ['approval_status' => $decision, ...($comment !== null ? ['comment' => $comment] : [])]);
            if ($completedNow) {
                $this->recur->handle($context, $task);
            }

            return [$task, $this->undo->issue(UndoDecideApproval::class, ['task_id' => $task->id, 'version_after' => $task->version, 'before' => $before])];
        });
    }

    /** @return array{approval_status: string|null, decided_by: string|null, decided_at: string|null, comment: string|null, completed_at: string|null, completed_by: string|null} */
    public static function snapshot(Task $task): array
    {
        return [
            'approval_status' => $task->approval_status,
            'decided_by' => $task->approval_decided_by,
            'decided_at' => $task->approval_decided_at?->utc()->toIso8601ZuluString(),
            'comment' => $task->approval_comment,
            'completed_at' => $task->completed_at?->utc()->toIso8601ZuluString(),
            'completed_by' => $task->completed_by,
        ];
    }
}
