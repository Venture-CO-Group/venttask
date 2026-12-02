<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use UnexpectedValueException;

/**
 * M7.6 (owner decision 2026-12-02): the workspace's tasks the caller may see — the API's task list,
 * usable with a session or a personal API key. Visibility is the model's default scope
 * (VisibleTasksScope: a task follows its root's projects, private tasks only for their creator and
 * assignees — rules 1, 2); deleted tasks never appear. Filters narrow that set, they never widen it.
 * Oldest first (by id), cursor-paginated; one query per page plus a fixed few for its extras.
 */
final class TaskList
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
    ) {}

    /**
     * @param  array{assignee?: string, project?: string, section?: string, completed?: bool, due_before?: string, due_after?: string, updated_since?: string, labels?: list<string>}  $filters
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function handle(WorkspaceContext $context, array $filters, int $limit): array
    {
        // A project or section filter names something the caller must see: an invisible one (a private
        // project they are not in, another workspace's) matches nothing — a visible task that also sits
        // in it must not tell that it exists (rule 2; security re-review S1).
        if (isset($filters['section'])) {
            $sectionProject = $this->db->table('sections')->where('id', $filters['section'])->value('project_id');
            if (! is_string($sectionProject) || $this->projects->rolesFor($context, [trim($sectionProject)]) === []) {
                return ['data' => [], 'next_cursor' => null];
            }
        }
        if (isset($filters['project']) && $this->projects->rolesFor($context, [$filters['project']]) === []) {
            return ['data' => [], 'next_cursor' => null];
        }

        $query = Task::query()->orderBy('id');
        $this->filter($query, $context, $filters);
        try {
            /** @var CursorPaginator<int, Task> $page */
            $page = $query->cursorPaginate($limit);
            $tasks = $page->items();
        } catch (UnexpectedValueException) {
            // A cursor that was not ours (no id in it): the request is wrong, not the server (re-review M2).
            throw ValidationException::withMessages(['cursor' => 'The cursor is not valid.']);
        }

        return ['data' => $this->present($context, $tasks), 'next_cursor' => $page->nextCursor()?->encode()];
    }

    /**
     * @param  Builder<Task>  $query
     * @param  array<string, mixed>  $filters
     */
    private function filter(Builder $query, WorkspaceContext $context, array $filters): void
    {
        if (isset($filters['assignee'])) {
            $sub = $filters['assignee'] === 'me' ? $context->sub : (string) $filters['assignee'];
            // ADR-0027: any of the task's assignees, not only the primary one.
            $query->whereExists(fn ($q) => $q->from('task_assignees')->whereColumn('task_assignees.task_id', 'tasks.id')->where('task_assignees.sub', $sub));
        }
        if (isset($filters['project'])) {
            // A subtask belongs where its root does.
            $query->whereExists(fn ($q) => $q->from('project_tasks')->whereColumn('project_tasks.task_id', 'tasks.root_id')->where('project_tasks.project_id', $filters['project']));
        }
        if (isset($filters['section'])) {
            $query->whereExists(fn ($q) => $q->from('project_tasks')->whereColumn('project_tasks.task_id', 'tasks.id')->where('project_tasks.section_id', $filters['section']));
        }
        if (isset($filters['completed'])) {
            $filters['completed'] ? $query->whereNotNull('completed_at') : $query->whereNull('completed_at');
        }
        // The due day: an all-day date as it is, a timed one by its UTC date.
        $due = "coalesce(tasks.due_on, (tasks.due_at at time zone 'UTC')::date)";
        if (isset($filters['due_before'])) {
            $query->whereRaw("{$due} <= ?::date", [$filters['due_before']]);
        }
        if (isset($filters['due_after'])) {
            $query->whereRaw("{$due} >= ?::date", [$filters['due_after']]);
        }
        if (isset($filters['updated_since'])) {
            $query->where('tasks.updated_at', '>=', Carbon::parse((string) $filters['updated_since'])->utc());
        }
        if (isset($filters['labels']) && $filters['labels'] !== []) {
            $query->whereExists(fn ($q) => $q->from('task_labels')->whereColumn('task_labels.task_id', 'tasks.id')->whereIn('task_labels.label_id', $filters['labels']));
        }
    }

    /**
     * @param  list<Task>  $tasks
     * @return list<array<string, mixed>>
     */
    private function present(WorkspaceContext $context, array $tasks): array
    {
        if ($tasks === []) {
            return [];
        }
        Task::loadAssignees($tasks);
        $ids = array_map(fn (Task $t): string => (string) $t->id, $tasks);
        $roots = array_values(array_unique(array_map(fn (Task $t): string => (string) $t->root_id, $tasks)));
        $placements = $this->db->table('project_tasks')->whereIn('task_id', array_values(array_unique([...$ids, ...$roots])))
            ->orderBy('created_at')->orderBy('id')->get(['task_id', 'project_id', 'section_id'])->groupBy(fn (object $p): string => trim((string) $p->task_id));
        $visible = $this->projects->rolesFor($context, $placements->flatten(1)->map(fn (object $p): string => trim((string) $p->project_id))->unique()->values()->all());
        $labels = $this->db->table('task_labels')->whereIn('task_id', $ids)->orderBy('created_at')->get(['task_id', 'label_id'])
            ->groupBy(fn (object $l): string => trim((string) $l->task_id));

        return array_map(function (Task $t) use ($placements, $visible, $labels): array {
            $id = (string) $t->id;
            // Only the projects this caller sees (a task may also sit in a private project of someone else).
            $projectIds = ($placements->get((string) $t->root_id) ?? collect())
                ->map(fn (object $p): string => trim((string) $p->project_id))->filter(fn (string $p): bool => isset($visible[$p]))->values()->all();
            $own = ($placements->get($id) ?? collect())->first(fn (object $p): bool => isset($visible[trim((string) $p->project_id)]));

            return [
                'id' => $id,
                'title' => (string) $t->title,
                'type' => (string) $t->type,
                'priority' => (string) $t->priority,
                'parent_id' => $t->parent_id,
                'project_ids' => $projectIds,
                'section_id' => $own?->section_id === null ? null : trim((string) $own->section_id),
                'assignee_sub' => $t->assignee_sub,
                'assignees' => $t->assignees(),
                'start_on' => $t->start_on?->format('Y-m-d'),
                'due_on' => $t->due_on?->format('Y-m-d'),
                'due_at' => $t->due_at?->utc()->toIso8601ZuluString(),
                'completed' => $t->completed_at !== null,
                'completed_at' => $t->completed_at?->utc()->toIso8601ZuluString(),
                'label_ids' => ($labels->get($id) ?? collect())->map(fn (object $l): string => trim((string) $l->label_id))->values()->all(),
                'created_by' => $t->created_by,
                'created_at' => $t->created_at?->utc()->toIso8601ZuluString(),
                'updated_at' => $t->updated_at?->utc()->toIso8601ZuluString(),
                'version' => (int) $t->version,
            ];
        }, $tasks);
    }
}
