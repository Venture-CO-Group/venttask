<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Projects\Application\Queries\ListProjects;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Application\Queries\Trash;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/** GET …/trash — deleted projects (project admins) and tasks, restorable for 30 days. */
final class TrashController
{
    public function __invoke(WorkspaceContext $context, Trash $trash, ListProjects $projects): JsonResponse
    {
        return new JsonResponse([
            'projects' => $projects->trashed($context),
            'tasks' => array_map(fn (Task $t): array => [
                ...TaskView::fields($t), 'deleted_at' => $t->deleted_at?->utc()->toIso8601ZuluString(), 'deleted_by' => $t->deleted_by,
            ], $trash->tasks($context)),
        ]);
    }
}
