<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Projects\Domain\Contracts\SectionContents;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Tasks\Application\Actions\CreateTask;
use App\Modules\Tasks\Application\Actions\TaskAssignees;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskType;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The Tasks side of the Projects contracts: templates (M6.5 T6 — read a tree, write one in bulk,
 * trash it for the Undo) and "is this section empty". A 200-task template is a handful of
 * multi-row inserts, not 200 task creations (PerformanceBudgetsTest).
 */
final class TemplateTasks implements SectionContents, TemplateTaskWriter
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $access,
        private readonly AuditLog $audit,
        private readonly CreateTask $create,
        private readonly TaskAssignees $assignees,
    ) {}

    /** @var array<string, bool> sub → may be assigned in the project being written */
    private array $assignable = [];

    private string $projectId = '';

    public function project(string $projectId): array
    {
        $placements = $this->db->table('project_tasks')->join('tasks', 'tasks.id', '=', 'project_tasks.task_id')
            ->where('project_tasks.project_id', $projectId)->whereNull('tasks.deleted_at')->whereNull('tasks.parent_id')
            ->orderBy('project_tasks.position')->orderBy('project_tasks.task_id')
            ->get(['project_tasks.task_id', 'project_tasks.section_id']);
        $trees = $this->trees(array_map(fn (object $p): string => trim((string) $p->task_id), $placements->all()));
        $out = [];
        foreach ($placements as $p) {
            $id = trim((string) $p->task_id);
            if (isset($trees[$id])) {
                $out[$p->section_id === null ? '' : (string) $p->section_id][] = $trees[$id];
            }
        }

        return $out;
    }

    public function task(WorkspaceContext $context, string $taskId): ?array
    {
        $task = Task::query()->find($taskId);
        if ($task === null || $this->access->roleFor($context, $task) === null) {
            return null;
        }
        $rows = $this->db->table('tasks')->where('root_id', $task->root_id)->whereNull('deleted_at')->orderBy('position')->orderBy('id')->get();
        $node = $this->build($rows->all(), $task->id);
        $projects = $this->db->table('project_tasks')->join('projects', 'projects.id', '=', 'project_tasks.project_id')
            ->where('project_tasks.task_id', $task->root_id)->whereNull('projects.deleted_at')
            ->orderBy('project_tasks.created_at')->orderBy('project_tasks.id')
            ->pluck('projects.visibility', 'projects.id')->mapWithKeys(fn ($v, $k): array => [trim((string) $k) => (string) $v])->all();

        return $node === null ? null : ['node' => $node, 'projects' => $projects];
    }

    public function write(WorkspaceContext $context, string $projectId, array $bySection, bool $atTop = false): array
    {
        $tasks = [];
        $links = [];
        $ids = [];
        $now = now();
        $projectPosition = null;
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:list:project:'.$projectId]);
        $this->assignable = [];
        $this->projectId = $projectId;
        foreach ($bySection as $sectionId => $roots) {
            $sectionId = $sectionId === '' ? null : (string) $sectionId;
            $query = $this->db->table('project_tasks')->where('project_id', $projectId)->where('section_id', $sectionId);
            $edge = $atTop ? $query->min('position') : $query->max('position');
            $keys = [];
            $last = $atTop ? null : ($edge === null ? null : (string) $edge);
            foreach ($roots as $_) {
                $last = FractionalIndex::between($last, $atTop && $edge !== null ? (string) $edge : null);
                $keys[] = $last;
            }
            foreach ($roots as $i => $root) {
                $projectPosition = FractionalIndex::between($projectPosition, null);
                $id = $this->rows($context, $root, null, null, $projectPosition, $tasks, $ids, $now);
                $links[] = [
                    'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'task_id' => $id,
                    'section_id' => $sectionId, 'position' => $keys[$i], 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($tasks, 300) as $chunk) {
            $this->db->table('tasks')->insert($chunk);
        }
        // A template node has one assignee: the list's primary (ADR-0027).
        $lists = [];
        foreach ($tasks as $row) {
            if (is_string($row['assignee_sub'] ?? null)) {
                $lists[(string) $row['id']] = [$row['assignee_sub']];
            }
        }
        $this->assignees->seed((string) $context->workspaceId, $lists);
        foreach (array_chunk($links, 500) as $chunk) {
            $this->db->table('project_tasks')->insert($chunk);
        }

        return $ids;
    }

    public function versions(array $taskIds): array
    {
        $out = [];
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            foreach ($this->db->table('tasks')->whereIn('id', $chunk)->whereNull('deleted_at')->get(['id', 'version']) as $row) {
                $out[trim((string) $row->id)] = (int) $row->version;
            }
        }

        return $out;
    }

    public function trash(WorkspaceContext $context, array $taskIds, string $batch): int
    {
        $count = 0;
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            $count += $this->db->table('tasks')->whereIn('id', $chunk)->whereNull('deleted_at')
                ->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'deleted_batch' => $batch, 'version' => $this->db->raw('version + 1'), 'updated_at' => now()]);
        }
        $this->audit->record('tasks.deleted', $context->workspaceId, 'task_batch', $batch, null, ['tasks' => $count, 'via' => 'template_undo'], $context->sub);

        return $count;
    }

    public function hasTasks(string $sectionId): bool
    {
        // Trashed tasks count: restoring one must find its section again.
        return ProjectTask::query()->where('section_id', $sectionId)->exists();
    }

    /**
     * The live subtrees of these top-level tasks, in two queries.
     *
     * @param  list<string>  $rootIds
     * @return array<string, array<string, mixed>>
     */
    private function trees(array $rootIds): array
    {
        $rows = [];
        foreach (array_chunk($rootIds, 1000) as $chunk) {
            array_push($rows, ...$this->db->table('tasks')->whereIn('root_id', $chunk)->whereNull('deleted_at')->orderBy('position')->orderBy('id')->get()->all());
        }
        $out = [];
        $byRoot = [];
        foreach ($rows as $row) {
            $byRoot[trim((string) $row->root_id)][] = $row;
        }
        foreach ($rootIds as $root) {
            $node = $this->build($byRoot[$root] ?? [], $root);
            if ($node !== null) {
                $out[$root] = $node;
            }
        }

        return $out;
    }

    /**
     * @param  list<object>  $rows  one tree's rows, ordered by position
     * @return array<string, mixed>|null
     */
    private function build(array $rows, string $topId): ?array
    {
        $byId = [];
        $children = [];
        foreach ($rows as $row) {
            $byId[trim((string) $row->id)] = $row;
            if ($row->parent_id !== null) {
                $children[trim((string) $row->parent_id)][] = trim((string) $row->id);
            }
        }
        $node = function (string $id, int $depth) use (&$node, $byId, $children): array {
            $row = $byId[$id];

            return [
                'id' => $id,
                'title' => (string) $row->title,
                'type' => (string) $row->type,
                'priority' => (string) $row->priority,
                'description' => $row->description === null ? null : json_decode((string) $row->description, true),
                'start_on' => $row->start_on === null ? null : substr((string) $row->start_on, 0, 10),
                'due_on' => $row->due_on === null ? null : substr((string) $row->due_on, 0, 10),
                'due_at' => $row->due_at === null ? null : (string) $row->due_at,
                'estimate_minutes' => $row->estimate_minutes === null ? null : (int) $row->estimate_minutes,
                'assignee_sub' => $row->assignee_sub === null ? null : (string) $row->assignee_sub,
                'completed' => $row->completed_at !== null,
                'subtasks' => $depth >= 6 ? [] : array_map(fn (string $c): array => $node($c, $depth + 1), $children[$id] ?? []),
            ];
        };

        return isset($byId[$topId]) ? $node($topId, 0) : null;
    }

    /**
     * Rows for one node and its subtree (depth-first), its id appended to $ids.
     *
     * @param  array<string, mixed>  $node
     * @param  list<array<string, mixed>>  $tasks
     * @param  list<string>  $ids
     */
    private function rows(WorkspaceContext $context, array $node, ?string $parentId, ?string $rootId, string $position, array &$tasks, array &$ids, mixed $now): string
    {
        $id = (string) Str::ulid();
        $ids[] = $id;
        $type = in_array($node['type'] ?? 'task', TaskType::TYPES, true) ? (string) $node['type'] : 'task';
        [$description, $text] = $this->description($node['description'] ?? null);
        $tasks[] = [
            'id' => $id,
            'workspace_id' => $context->workspaceId,
            'parent_id' => $parentId,
            'root_id' => $rootId ?? $id,
            'title' => mb_substr((string) $node['title'], 0, 500),
            'type' => $type,
            'approval_status' => TaskType::initialStatus($type),
            'priority' => (string) ($node['priority'] ?? 'none'),
            'description' => $description === null ? null : json_encode($description, JSON_THROW_ON_ERROR),
            'description_text' => $text,
            'start_on' => $node['start_on'] ?? null,
            'due_on' => ($node['due_at'] ?? null) === null ? ($node['due_on'] ?? null) : null, // one of the two (spec 8.1)
            'due_at' => $node['due_at'] ?? null,
            'estimate_minutes' => $node['estimate_minutes'] ?? null,
            'assignee_sub' => $this->assignee($context, $node['assignee_sub'] ?? null),
            'position' => $position,
            'created_by' => $context->sub,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $childPosition = null;
        foreach ($node['subtasks'] ?? [] as $child) {
            $childPosition = FractionalIndex::between($childPosition, null);
            $this->rows($context, $child, $id, $rootId ?? $id, $childPosition, $tasks, $ids, $now);
        }

        return $id;
    }

    /**
     * M6.10: a template's (or a duplicate's) assignee — kept only for a member who may be assigned
     * in this project (CreateTask's rule: a member who sees it); anyone else, quietly no one.
     */
    private function assignee(WorkspaceContext $context, mixed $sub): ?string
    {
        if (! is_string($sub) || $sub === '') {
            return null;
        }
        if (! array_key_exists($sub, $this->assignable)) {
            try {
                $this->create->checkAssignee($context, $sub, [$this->projectId]);
                $this->assignable[$sub] = true;
            } catch (HttpException) {
                $this->assignable[$sub] = false;
            }
        }

        return $this->assignable[$sub] ? $sub : null;
    }

    /** @return array{0: array<string, mixed>|null, 1: string|null} */
    private function description(mixed $document): array
    {
        if (! is_array($document)) {
            return [null, null];
        }
        try {
            $clean = RichText::clean($document, [], true);

            return [$clean->document, $clean->text];
        } catch (InvalidRichText) {
            return [null, null];
        }
    }
}
