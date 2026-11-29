<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Collaboration\Application\Queries\CommentCounts;
use App\Modules\Files\Application\Queries\CoverImages;
use App\Modules\Files\Application\Queries\FileCounts;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A project's sections and tasks for the list and board views: one query for the tasks with their
 * section, position and subtask counter (no N+1), keyset-paginated by (position, task id).
 * Positions are per section, so the client groups by section_id and keeps the order it receives.
 */
final class ProjectBoard
{
    public function __construct(
        private readonly ProjectAccess $projects,
        private readonly ProjectSections $sections,
        private readonly CommentCounts $comments,
        private readonly FileCounts $files,
        private readonly CoverImages $covers,
    ) {}

    /** @return array{role: ProjectRole, sections: list<array{id: string, name: string, position: string, is_done_column: bool, wip_limit: int|null}>, tasks: list<Task>, next_cursor: string|null} */
    public function handle(WorkspaceContext $context, string $projectId, ?string $cursor = null, int $perPage = 500): array
    {
        $role = $this->projects->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }

        // Two plain index lookups instead of one join whose plan depends on table statistics:
        // the page of placements (project_id, position), then those tasks by primary key with one
        // lateral pass over their live subtasks. RLS applies to both. No N+1: two queries per page.
        $after = $cursor !== null ? self::decode($cursor) : null;
        $page = DB::table('project_tasks')
            ->where('project_id', $projectId)
            ->when($after !== null, fn ($q) => $q->whereRaw('(position, task_id) > (?, ?)', $after))
            ->orderBy('position')->orderBy('task_id')
            ->limit($perPage + 1)
            ->get(['task_id', 'section_id', 'position'])->all();

        $next = null;
        if (count($page) > $perPage) {
            array_pop($page);
            $last = end($page);
            // The cursor follows the placements, so a deleted task inside a page does not stop paging.
            $next = rtrim(strtr(base64_encode(json_encode([$last->position, $last->task_id], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        }

        // The project's visibility was checked above and a placement makes its task visible:
        // the per-row visibility scope would only repeat that check 500 times.
        $byId = Task::query()->withoutGlobalScope('visible')
            ->whereIn('tasks.id', array_map(fn (object $p): string => (string) $p->task_id, $page))
            ->leftJoinLateral(
                DB::query()->from('tasks as s')->whereColumn('s.parent_id', 'tasks.id')->whereNull('s.deleted_at')
                    ->selectRaw('count(*) as total, count(s.completed_at) as done'),
                'sub',
            )
            ->select('tasks.*', 'sub.total as subtasks_total', 'sub.done as subtasks_done')
            ->get()->keyBy('id');

        $ids = array_map(fn (object $p): string => (string) $p->task_id, $page);
        $comments = $this->comments->forTasks($ids);
        $files = $this->files->forTasks($ids);
        // T7: covers in one query; only those a clean thumbnail exists for.
        $covers = $this->covers->forTasks(array_filter($byId->map(fn (Task $t): ?string => $t->cover_file_id)->all(), fn (?string $f): bool => $f !== null));
        $tasks = [];
        foreach ($page as $placement) {
            $task = $byId->get((string) $placement->task_id);
            if ($task instanceof Task) {
                $task->setAttribute('board_section_id', $placement->section_id);
                $task->setAttribute('board_position', $placement->position);
                $task->setAttribute('comment_count', $comments[(string) $placement->task_id] ?? 0);
                $task->setAttribute('file_count', $files[(string) $placement->task_id] ?? 0);
                $task->setAttribute('board_cover', $covers[(string) $placement->task_id] ?? null);
                $tasks[] = $task;
            }
        }

        return [
            'role' => $role,
            'sections' => $this->sections->ofProject($projectId),
            'tasks' => $tasks,
            'next_cursor' => $next,
        ];
    }

    /** @return array{0: string, 1: string} */
    private static function decode(string $cursor): array
    {
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
        if (! is_array($data) || ! is_string($data[0] ?? null) || ! is_string($data[1] ?? null)) {
            throw ValidationException::withMessages(['cursor' => 'Invalid cursor.']);
        }

        return [$data[0], $data[1]];
    }
}
