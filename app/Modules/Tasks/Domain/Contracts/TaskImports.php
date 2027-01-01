<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * Writes for an import run (spec 11.4, rule 8): tasks as the source has them, quietly — no
 * notification, no activity row per field; one "imported" activity when a task arrives. Called
 * inside the run's transaction and scope; the caller has checked who may import.
 */
interface TaskImports
{
    /**
     * Creates the task (`id` null) or brings an earlier imported one up to date. New tasks go to
     * the end of their section (or their parent's subtasks); an updated one keeps its place.
     *
     * @param  array{id: string|null, project_id: string, section_id: string|null, parent_id: string|null, title: string,
     *     notes: string, assignee_sub: string|null, start_on: string|null, due_on: string|null, due_at: string|null,
     *     completed_at: string|null, created_at: string|null, source: string, type?: string, approval_status?: string|null, estimate_minutes?: int, co_assignees?: list<string>, keep_assignees?: bool}  $task
     * @return array{id: string, changed: bool, version: int}
     */
    public function write(WorkspaceContext $context, array $task): array;

    /**
     * M6.4 T5: a time entry the source logged on the task (Asana's time tracking), source `import`,
     * whole minutes on its day; the new entry's id (the run's Undo takes it away again).
     */
    public function logTime(WorkspaceContext $context, string $taskId, string $sub, int $minutes, string $spentOn, ?string $note = null): string;

    /**
     * Undo of a run: the time entries it logged.
     *
     * @param  list<string>  $entryIds
     */
    public function forgetTime(WorkspaceContext $context, array $entryIds): int;

    /** The task also lives in this project (Asana multi-homing); the new membership row, or null if it already did. */
    public function addToProject(WorkspaceContext $context, string $taskId, string $projectId, ?string $sectionId): ?string;

    /**
     * Undo of a run: the project memberships it added to tasks it did not create.
     *
     * @param  list<string>  $rowIds
     */
    public function unlink(WorkspaceContext $context, array $rowIds): void;

    /** @param  list<string>  $blockerIds  tasks this one waits on (added; existing ones kept) */
    public function waitOn(WorkspaceContext $context, string $taskId, array $blockerIds): void;

    /**
     * Gives still unassigned tasks to someone who joined after being invited by the import.
     *
     * @param  list<string>  $taskIds
     */
    public function assign(WorkspaceContext $context, array $taskIds, string $sub): int;

    /**
     * The same where the source had several people on the task (ADR-0027): added after whoever is on it.
     *
     * @param  list<string>  $taskIds
     */
    public function addAssignee(WorkspaceContext $context, array $taskIds, string $sub): int;

    /**
     * @param  list<string>  $taskIds
     * @return array<string, int> id → version, for the tasks that still exist (not trashed)
     */
    public function versions(array $taskIds): array;

    /**
     * Undo of a run: these tasks go to the trash in one batch (restorable for its retention).
     *
     * @param  list<string>  $taskIds
     */
    public function trash(WorkspaceContext $context, array $taskIds, string $batch): int;
}
