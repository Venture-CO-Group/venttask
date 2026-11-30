<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.2 T9 (Figma 139:20343): what a task link shows to this viewer. A task they may see: title,
 * status, type, its first visible project and section. Anything else — private, in a private
 * project, deleted, in another workspace or never there — is the same `{id, restricted: true}`,
 * so a link tells neither a title nor that the task exists (rules 1, 2).
 */
final class TaskCards
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly ProjectNames $names,
        private readonly ProfileNames $people,
    ) {}

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>> one card per id, in the order asked
     */
    public function of(WorkspaceContext $context, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        // The default scope sees only what this viewer may see; deleted tasks are not found.
        $tasks = $ids === [] ? collect() : Task::query()->whereIn('id', $ids)->get()->keyBy('id');
        $roots = $tasks->map(fn (Task $t): string => (string) ($t->root_id ?? $t->id))->all();
        $placements = $roots === [] ? collect() : $this->db->table('project_tasks')->whereIn('task_id', array_values(array_unique($roots)))
            ->orderBy('created_at')->orderBy('id')->get(['task_id', 'project_id', 'section_id'])->groupBy('task_id');
        $visible = $this->access->rolesFor($context, array_values(array_unique($placements->flatten(1)->pluck('project_id')->map(fn ($id): string => (string) $id)->all())));
        $first = [];
        foreach ($roots as $taskId => $root) {
            $first[$taskId] = null;
            foreach ($placements->get($root) ?? [] as $p) {
                if (isset($visible[(string) $p->project_id])) {
                    $first[$taskId] = $p;
                    break;
                }
            }
        }
        $names = $this->names->of(
            array_values(array_unique(array_map(fn (object $p): string => (string) $p->project_id, array_filter($first)))),
            array_values(array_unique(array_filter(array_map(fn (object $p): ?string => $p->section_id === null ? null : (string) $p->section_id, array_filter($first))))),
        );

        // M6.6 E2: an embedded task card also shows the assignee and the due date.
        $assignees = $this->people->of($tasks->pluck('assignee_sub')->filter(fn ($s): bool => is_string($s) && $s !== '')->map(fn ($s): string => (string) $s)->unique()->values()->all());

        return array_map(function (string $id) use ($tasks, $first, $names, $assignees): array {
            $task = $tasks->get($id);
            if (! $task instanceof Task) {
                return ['id' => $id, 'restricted' => true];
            }
            $place = $first[$id] ?? null;

            return [
                'id' => $id,
                'restricted' => false,
                'title' => $task->title,
                'completed' => $task->completed_at !== null,
                'type' => $task->type ?? 'task',
                'approval_status' => $task->approval_status,
                'project_id' => $place === null ? null : (string) $place->project_id,
                'project_name' => $place === null ? null : ($names['projects'][(string) $place->project_id]['name'] ?? null),
                'section_name' => $place === null || $place->section_id === null ? null : ($names['sections'][(string) $place->section_id] ?? null),
                'assignee' => is_string($task->assignee_sub) && $task->assignee_sub !== '' ? ['sub' => $task->assignee_sub, 'name' => $assignees[$task->assignee_sub] ?? ''] : null,
                'due_on' => $task->due_on?->format('Y-m-d'),
            ];
        }, $ids);
    }
}
