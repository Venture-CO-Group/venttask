<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** What every task write shares: find a visible task (404), check the role (403), audit + outbox, list locks. */
final class TaskWrites
{
    public function __construct(
        public readonly ConnectionInterface $db,
        public readonly TaskAccess $access,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly ActivityLog $activities,
        private readonly Followers $followers,
    ) {}

    /** @return array{0: Task, 1: ProjectRole} the locked, visible task and the user's role on it */
    public function find(WorkspaceContext $context, string $taskId, bool $trashed = false): array
    {
        $query = $trashed ? Task::onlyTrashed() : Task::query();
        $task = $query->whereKey($taskId)->lockForUpdate()->first();
        $role = $task === null ? null : $this->access->roleFor($context, $task);
        if ($task === null || $role === null) {
            throw new ResourceNotFound;
        }

        return [$task, $role];
    }

    public function requireEdit(?ProjectRole $role): void
    {
        if (! ($role?->canEditTasks() ?? false)) {
            throw new Forbidden;
        }
    }

    /**
     * @param  array<string, mixed>|null  $fields
     * @return list<string>
     */
    private static function assigned(?array $fields): array
    {
        if (is_array($fields['assignees'] ?? null)) {
            return array_values(array_map('strval', $fields['assignees']));
        }

        return is_string($fields['assignee_sub'] ?? null) ? [$fields['assignee_sub']] : [];
    }

    /** Serialises writers of one ordered list (a project's tasks, a parent's subtasks). */
    public function lockList(string $key): void
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:list:'.$key]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  bool  $activity  false: audit and outbox only (M7.10: a shared-editing checkpoint within a sitting)
     */
    public function record(WorkspaceContext $context, string $kind, string $taskId, ?array $before, ?array $after, bool $activity = true): void
    {
        $this->audit->record("task.{$kind}", $context->workspaceId, 'task', $taskId, $before, $after, $context->sub);
        if ($activity) {
            $this->activities->record($context, $taskId, $kind, $before, $after);
        }
        // ADR-0027: who it is assigned to — the whole list when the change carries it, else the primary.
        $assignedBefore = self::assigned($before);
        $assignedAfter = self::assigned($after);
        $added = array_values(array_diff($assignedAfter, $assignedBefore));
        // Who follows (spec 8.1): its creator, and whoever it is assigned to.
        if ($kind === 'created') {
            $this->followers->add($context, $taskId, array_values(array_unique([$context->sub, ...$assignedAfter])));
        } elseif ($added !== []) {
            $this->followers->add($context, $taskId, $added);
        }
        // Who must hear that it left them: the project it was moved out of, the assignees taken off.
        $formerProjects = array_values(array_filter([is_string($before['project_id'] ?? null) ? $before['project_id'] : null]));
        $formerSubs = array_values(array_diff($assignedBefore, $assignedAfter));
        // M7.8 (ADR-0022): plus where it went and its priority — what automation triggers listen for.
        $values = array_intersect_key($after ?? [], array_flip(['assignee_sub', 'assignees', 'completed', 'due_on', 'due_at', 'approval_status', 'project_id', 'section_id', 'priority']));
        if (array_key_exists('completed', $before ?? []) && array_key_exists('completed', $after ?? []) && $before['completed'] !== $after['completed']) {
            $values['completed_changed'] = true; // a move into (or out of) the done column
        }
        if (array_key_exists('section_id', $before ?? []) && array_key_exists('section_id', $after ?? []) && $before['section_id'] !== $after['section_id']) {
            $values['section_changed'] = true; // into another section — not a reorder within one
        }
        if (array_key_exists('assignees', $after ?? [])) {
            $values['assignees_added'] = $added; // the assignment notification goes to these only
        }
        $this->outbox->record(new TaskChanged($kind, (string) $context->workspaceId, $taskId, $context->sub, '', $formerProjects, $formerSubs, array_keys($after ?? []), $values));
    }
}
