<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.7 (ADR-0021): a task as an outgoing webhook carries it — the /v1 shape (TaskView), seen with the
 * rights of $context (the endpoint's creator, right now). Null when they cannot see it: a private task
 * or project they are not in never leaves (rule 2). Call inside the workspace's scope.
 *
 * What only the viewer has on a task (whether they follow it, their own reminders, their role, the
 * public form's sender) is not part of it: an endpoint is a system, not that person.
 */
final class TaskPayload
{
    /** Per-viewer fields of TaskView that a webhook leaves out. */
    public const PERSONAL = ['following', 'reminders', 'role', 'submission'];

    public function __construct(
        private readonly TaskAccess $access,
        private readonly TaskView $view,
    ) {}

    /** @return array<string, mixed>|null */
    public function of(WorkspaceContext $context, string $taskId): ?array
    {
        $task = Task::query()->withoutGlobalScope('visible')->whereKey($taskId)->first();
        $role = $task === null ? null : $this->access->roleFor($context, $task);
        if ($task === null || $role === null) {
            return null;
        }

        return array_diff_key($this->view->of($task, $role, $context), array_flip(self::PERSONAL));
    }

    /** Whether $context could see the task — also once it is in the trash (task.deleted carries only its id). */
    public function visibleEvenTrashed(WorkspaceContext $context, string $taskId): bool
    {
        $task = Task::withTrashed()->withoutGlobalScope('visible')->whereKey($taskId)->first();

        return $task !== null && $this->access->roleFor($context, $task) !== null;
    }
}
