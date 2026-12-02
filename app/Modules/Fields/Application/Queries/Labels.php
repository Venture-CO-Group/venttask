<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Projects\Application\Queries\ListProjects;
use App\Modules\Tasks\Application\Queries\TaskIds;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** The workspace's labels (pickers, Settings · Labels) — inside the workspace scope. */
final class Labels
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
        private readonly ListProjects $projects,
        private readonly TaskIds $tasks,
    ) {}

    /**
     * M7.9 (public board, review): the live labels on these tasks only — name and colour, one query,
     * nothing about who made them or how often they are used. The caller passes ids it may show.
     *
     * @param  list<string>  $taskIds
     * @return array<string, list<array{name: string, color: string}>> task id → labels, by name
     */
    public function ofTasks(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->table('task_labels as tl')->join('labels as l', 'l.id', '=', 'tl.label_id')
            ->whereIn('tl.task_id', $taskIds)->whereNull('l.deleted_at')
            ->orderByRaw('lower(l.name)')->get(['tl.task_id', 'l.name', 'l.color']);
        foreach ($rows as $row) {
            $out[trim((string) $row->task_id)][] = ['name' => (string) $row->name, 'color' => (string) $row->color];
        }

        return $out;
    }

    /**
     * Members see every label; a guest only the ones used on tasks of the projects shared with
     * them (a label's name may say more than they should know).
     *
     * @return list<array{id: string, name: string, color: string, tasks: int, created_by: array{sub: string, name: string}}>
     */
    public function for(WorkspaceContext $context): array
    {
        $only = null;
        if ($context->role === 'guest') {
            $taskIds = [];
            foreach ($this->projects->handle($context, 200)->items() as $project) {
                $taskIds = [...$taskIds, ...$this->tasks->inProject((string) $project->id)];
            }
            $only = $taskIds === [] ? [] : $this->db->table('task_labels')->whereIn('task_id', array_slice($taskIds, 0, 20000))->distinct()->pluck('label_id')->all();
        }
        $rows = $this->db->table('labels as l')->whereNull('l.deleted_at')->when($only !== null, fn ($q) => $q->whereIn('l.id', $only))
            ->orderByRaw('lower(l.name)')->limit(1000)
            ->selectRaw('l.id, l.name, l.color, l.created_by, (select count(*) from task_labels tl where tl.label_id = l.id) as tasks')->get();
        $names = $context->role === 'guest' ? [] : $this->names->of($rows->pluck('created_by')->map(fn ($s): string => (string) $s)->unique()->values()->all());

        return $rows->map(fn (object $l): array => [
            'id' => trim((string) $l->id), 'name' => (string) $l->name, 'color' => (string) $l->color, 'tasks' => $context->role === 'guest' ? 0 : (int) $l->tasks,
            'created_by' => ['sub' => $context->role === 'guest' ? '' : (string) $l->created_by, 'name' => $names[(string) $l->created_by] ?? ''],
        ])->all();
    }
}
