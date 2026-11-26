<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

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
}
