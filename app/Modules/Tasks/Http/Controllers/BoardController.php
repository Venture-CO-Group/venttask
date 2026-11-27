<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Queries\ProjectBoard;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET …/projects/{project}/tasks — sections and tasks for the list and the board. */
final class BoardController
{
    public function __invoke(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectBoard $board): JsonResponse
    {
        $result = $board->handle($context, $project, $request->query('cursor') !== null ? (string) $request->query('cursor') : null);

        return new JsonResponse([
            'role' => $result['role']->value,
            'sections' => $result['sections'],
            'data' => array_map(fn (Task $t): array => [
                ...TaskView::fields($t),
                'section_id' => $t->getAttribute('board_section_id'),
                'position' => $t->getAttribute('board_position'),
                'subtasks' => ['total' => (int) $t->getAttribute('subtasks_total'), 'done' => (int) $t->getAttribute('subtasks_done')],
                'comments' => (int) $t->getAttribute('comment_count'),
                'files' => (int) $t->getAttribute('file_count'),
            ], $result['tasks']),
            'next_cursor' => $result['next_cursor'],
        ]);
    }
}
