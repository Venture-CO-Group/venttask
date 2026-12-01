<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.5 T6: the Tasks side of templates (Projects owns no tasks). Reads a project's or a task's
 * tree for a snapshot, writes a template's tree — quietly, inside the caller's transaction: no
 * notification, no follower, no activity row (like the onboarding starter before it) — and takes
 * an applied tree away again for its Undo.
 *
 * A tree node (read and write alike): {title, type, priority, description (Tiptap JSON|null),
 * start_on, due_on (Y-m-d|null), due_at (ISO-8601 UTC|null), estimate_minutes (int|null), subtasks[node]};
 * a read node also carries its `id`, `assignee_sub` and `completed`; a written one may carry an
 * `assignee_sub` (M6.10) — kept only for someone who may be assigned in that project.
 */
interface TemplateTaskWriter
{
    /**
     * The project's live tasks: section id ('' = no section) → its top-level tasks in board order,
     * each with its live subtasks in order.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function project(string $projectId): array;

    /**
     * One task with its live subtasks, when the person sees it; with the projects its top-level
     * task lives in (visibility of each: 'workspace' | 'private').
     *
     * @return array{node: array<string, mixed>, projects: array<string, string>}|null
     */
    public function task(WorkspaceContext $context, string $taskId): ?array;

    /**
     * Writes the trees into the project: section id ('' = no section) → top-level nodes, in order.
     * $atTop puts them at the top of their section (a task template, like "New task"); otherwise
     * they follow what is there. Approval tasks start pending.
     *
     * @param  array<string, list<array<string, mixed>>>  $bySection
     * @return list<string> the new ids, depth-first in the given order (a root, then its subtree)
     */
    public function write(WorkspaceContext $context, string $projectId, array $bySection, bool $atTop = false): array;

    /**
     * @param  list<string>  $taskIds
     * @return array<string, int> id → version, for the tasks still live
     */
    public function versions(array $taskIds): array;

    /**
     * The Undo of an applied task template: these tasks go to the trash in one batch.
     *
     * @param  list<string>  $taskIds
     */
    public function trash(WorkspaceContext $context, array $taskIds, string $batch): int;
}
