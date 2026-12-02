<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Fields\Domain\Contracts\TaskCopies;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tasks\Domain\TaskType;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * spec 23.2 T1 (Figma 139:19635): a copy of a task with what was chosen — right after the original,
 * in its section (or under the same parent). The one who copies is its author; an approval copy
 * asks again (pending). One transaction; its Undo trashes the copy (rule 4).
 *
 * Attachments are not offered: a file belongs to exactly one task in the Files module (its bytes
 * go when that task is purged), so a copy cannot reference them safely yet (PHASE M6.2 deviation).
 */
final class DuplicateTask
{
    public const OPTIONS = ['description', 'subtasks', 'assignee', 'dates', 'labels', 'followers', 'projects'];

    /** At most this many tasks in one copy (the task and its subtree). */
    public const MAX_TASKS = 500;

    private int $copied = 0;

    public function __construct(
        private readonly TaskWrites $writes,
        private readonly CreateTask $create,
        private readonly PlaceTask $place,
        private readonly TaskCopies $fields,
        private readonly Followers $followers,
        private readonly UndoTokens $undo,
        private readonly ProjectAccess $projects,
    ) {}

    /**
     * @param  array<string, bool>  $include  OPTIONS → chosen (missing = no)
     * @return array{0: Task, 1: IssuedUndo}
     */
    public function handle(WorkspaceContext $context, string $taskId, string $title, array $include): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $title, $include): array {
            [$original, $role] = $this->writes->find($context, $taskId);
            $this->writes->requireEdit($role);
            $this->copied = 0;

            $placements = ProjectTask::query()->where('task_id', $original->id)->orderBy('created_at')->orderBy('id')->get()
                ->filter(fn (ProjectTask $p): bool => $this->projects->roleFor($context, (string) $p->project_id)?->canEditTasks() ?? false)
                ->values();
            $first = $placements->first();
            $place = $original->parent_id !== null
                ? ['parent_id' => $original->parent_id, 'after_id' => $original->id]
                : ($first === null ? [] : ['project_id' => (string) $first->project_id, 'section_id' => $first->section_id, 'after_id' => $original->id]);

            $copy = $this->copy($context, $original, $title, $include, $place);
            if (($include['projects'] ?? false) && $original->parent_id === null) {
                foreach ($placements->slice(1) as $p) {
                    $this->place->addToProject($context, $copy->id, (string) $p->project_id, $p->section_id === null ? null : (string) $p->section_id);
                }
            }
            $copy->refresh();

            return [$copy, $this->undo->issue(UndoDuplicateTask::class, ['task_id' => $copy->id, 'version_after' => $copy->version])];
        });
    }

    /**
     * @param  array<string, bool>  $include
     * @param  array<string, mixed>  $place  project_id + section_id + after_id, or parent_id (+ after_id), or nothing (private)
     */
    private function copy(WorkspaceContext $context, Task $from, string $title, array $include, array $place): Task
    {
        if (++$this->copied > self::MAX_TASKS) {
            throw TaskRules::copyTooLarge();
        }
        $dates = $include['dates'] ?? false;
        $copy = $this->create->handle($context, [
            ...$place,
            'title' => $title,
            'type' => in_array($from->type, TaskType::TYPES, true) ? $from->type : 'task',
            'priority' => $from->priority,
            // ADR-0027: "Assignee" copies every assignee, in order.
            'assignees' => ($include['assignee'] ?? false) ? $from->assignees() : [],
            'start_on' => $dates ? $from->start_on?->format('Y-m-d') : null,
            'due_on' => $dates ? $from->due_on?->format('Y-m-d') : null,
            'due_at' => $dates ? $from->due_at : null,
        ]);
        if (($include['description'] ?? false) && $from->description !== null) {
            $copy->description = $from->description;
            $copy->description_text = $from->description_text;
            $copy->save();
        }
        if ($include['labels'] ?? false) {
            $this->fields->copy($context, $from->id, $copy->id, $this->create->projectsOfRoot($copy->root_id));
        }
        if ($include['followers'] ?? false) {
            $this->followers->add($context, $copy->id, $this->followers->of($from->id));
        }
        if ($include['subtasks'] ?? false) {
            foreach (Task::query()->where('parent_id', $from->id)->orderBy('position')->get() as $sub) {
                $this->copy($context, $sub, $sub->title, $include, ['parent_id' => $copy->id]);
            }
        }

        return $copy;
    }
}
