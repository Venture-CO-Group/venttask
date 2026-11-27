<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The trash (spec 8.5): deleted tasks this user can see, one row per deletion (not every subtask). */
final class Trash
{
    /** @return list<Task> */
    public function tasks(WorkspaceContext $context, int $limit = 500): array
    {
        // Visibility: the model's default scope (VisibleTasksScope); deleted tasks follow their root.
        return Task::onlyTrashed()
            // The first task of each deletion batch: its parent is not in the same batch.
            ->whereRaw('not exists (select 1 from tasks p where p.id = tasks.parent_id and p.deleted_batch = tasks.deleted_batch)')
            ->orderByDesc('deleted_at')->orderBy('id')
            ->limit($limit)
            ->get()->all();
    }

    /**
     * The projects a (trashed) task was in, among the ones the person can see — "From" in the list.
     *
     * @param  list<string>  $rootIds
     * @return array<string, list<string>> root id → project ids
     */
    public function projectsOf(array $rootIds): array
    {
        if ($rootIds === []) {
            return [];
        }
        $out = [];
        foreach (ProjectTask::query()->whereIn('task_id', array_values(array_unique($rootIds)))->orderBy('created_at')->get(['task_id', 'project_id']) as $placement) {
            $out[(string) $placement->task_id][] = (string) $placement->project_id;
        }

        return $out;
    }
}
