<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 422 with a stable code for task rules that are not field validation. */
final class TaskRules extends HttpException implements HasErrorCode
{
    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct(422, $message);
    }

    public static function subtaskInProject(): self
    {
        return new self('A subtask lives under its parent, not in a project.', 'subtask_in_project');
    }

    public static function lastProject(): self
    {
        return new self('A task keeps at least one project; delete it instead.', 'last_project');
    }

    public static function parentDeleted(): self
    {
        return new self('Restore the parent task first.', 'parent_deleted');
    }

    public static function notAMember(): self
    {
        return new self('The assignee is not a member of this workspace.', 'assignee_not_member');
    }

    public static function assigneeCannotSee(): self
    {
        return new self('The assignee cannot see this project.', 'assignee_cannot_see');
    }

    public static function sectionOutsideProject(): self
    {
        return new self('The section belongs to another project.', 'section_outside_project');
    }

    public static function startAfterDue(): self
    {
        return new self('The start date is after the due date.', 'start_after_due');
    }

    public static function notAnApproval(): self
    {
        return new self('Only an approval takes a decision.', 'not_an_approval');
    }

    public static function approvalDecidedByOther(): self
    {
        return new self('Another assignee has already decided this approval.', 'approval_already_decided');
    }

    public static function tooManyAssignees(): self
    {
        return new self('A task has at most 20 assignees.', 'too_many_assignees');
    }

    public static function approvalNotDecided(): self
    {
        return new self('Only a decided approval can be asked again.', 'approval_not_decided');
    }

    public static function parentNotShared(): self
    {
        return new self('The new parent is not in this task\'s projects.', 'parent_not_shared');
    }

    public static function parentInSubtree(): self
    {
        return new self('A task cannot go under itself or one of its subtasks.', 'parent_in_subtree');
    }

    public static function coverNotAllowed(): self
    {
        return new self('Only a clean image attached to this task can be its cover.', 'cover_not_allowed');
    }

    public static function copyTooLarge(): self
    {
        return new self('This task has too many subtasks to copy at once.', 'copy_too_large');
    }

    public static function reminderInPast(): self
    {
        return new self('A reminder needs a moment in the future.', 'reminder_in_past');
    }

    public static function tooManyReminders(): self
    {
        return new self('This task already has as many reminders as it may.', 'too_many_reminders');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
