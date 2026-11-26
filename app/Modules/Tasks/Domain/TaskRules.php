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

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
