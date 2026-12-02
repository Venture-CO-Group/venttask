<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Tasks\Domain\UndoConflict;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Carbon;

/**
 * The Undo of an approval decision (M6.10, Figma 153:25694 dev note 2; rule 4): the status, the
 * decision's details and the completion as they were. Only while nobody changed the task since
 * (409 otherwise) and only for the one who decided. A taken-back decision is a timeline line but
 * tells the requester nothing new (the kind is not "approval").
 */
final class UndoDecideApproval implements Undoable
{
    public function __construct(private readonly TaskWrites $writes) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->writes->db->transaction(function () use ($payload, $context): void {
            [$task] = $this->writes->find($context, (string) $payload['task_id']);
            // Whoever decided takes it back — still one of its assignees (ADR-0027).
            if (! in_array($context->sub, $task->assignees(), true) || $task->approval_decided_by !== $context->sub) {
                throw new Forbidden;
            }
            if ($task->version !== (int) $payload['version_after']) {
                throw new UndoConflict;
            }
            /** @var array{approval_status: string|null, decided_by: string|null, decided_at: string|null, comment: string|null, completed_at: string|null, completed_by: string|null} $before */
            $before = $payload['before'];
            $now = $task->approval_status;
            $task->approval_status = $before['approval_status'];
            $task->approval_decided_by = $before['decided_by'];
            $task->approval_decided_at = $before['decided_at'] === null ? null : Carbon::parse($before['decided_at']);
            $task->approval_comment = $before['comment'];
            $task->completed_at = $before['completed_at'] === null ? null : Carbon::parse($before['completed_at']);
            $task->completed_by = $before['completed_by'];
            $task->version++;
            $task->save();
            $this->writes->record($context, 'approval_undone', $task->id, ['approval_status' => $now], ['approval_status' => $before['approval_status']]);
        });
    }
}
