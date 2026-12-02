<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Queries\AssignableMembers;
use App\Modules\Tasks\Application\Queries\BlockedTasks;
use App\Modules\Tasks\Application\Queries\ProjectBoard;
use App\Modules\Tasks\Application\Queries\TaskTime;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Http\Requests\BoardRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/**
 * GET …/projects/{project}/tasks — sections and tasks for the list and the board; `?view=table` (M7.4)
 * adds each row's logged minutes (one more query per page, never per row).
 */
final class BoardController
{
    public function __invoke(BoardRequest $request, string $slug, string $project, WorkspaceContext $context, ProjectBoard $board, BlockedTasks $blocked, TaskTime $time): JsonResponse
    {
        $result = $board->handle($context, $project, $request->query('cursor') !== null ? (string) $request->query('cursor') : null);
        Task::loadAssignees($result['tasks']); // M7.2a: every row's assignees, one query
        $ids = array_map(fn (Task $t): string => (string) $t->id, $result['tasks']);
        $waiting = $blocked->among($ids);
        $blockers = $blocked->withinProject($ids, $project); // M7.5: the Timeline's dependency arrows
        $logged = $request->query('view') === 'table' ? $time->loggedFor($ids) : null;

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
                'blocked' => isset($waiting[(string) $t->id]), // waits on an unfinished task (spec 8.1)
                'blocked_by' => $blockers[(string) $t->id] ?? [], // M7.5: its blockers on this board
                'cover' => $t->getAttribute('board_cover'), // T7: a clean thumbnail, or null
                ...($logged === null ? [] : ['logged_minutes' => $logged[(string) $t->id] ?? 0]),
            ], $result['tasks']),
            'next_cursor' => $result['next_cursor'],
        ]);
    }

    /** M7.2a: GET …/projects/{project}/assignable — the subs that may be assigned in this project (rule 2). */
    public function assignable(string $slug, string $project, WorkspaceContext $context, AssignableMembers $assignable): JsonResponse
    {
        return new JsonResponse(['data' => $assignable->of($context, $project)], 200, ['Cache-Control' => 'no-store, private']);
    }
}
