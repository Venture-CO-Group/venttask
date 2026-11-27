<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Waits on" (spec 8.1): a task is blocked by other tasks — a mark for people, no scheduling.
 * Whoever may edit the task sets it; the blockers must be tasks they can see; never itself, never
 * a circle (A waits on B while B waits on A, however long the chain).
 */
final class ManageDependencies
{
    public const MAX = 20;

    public function __construct(
        private readonly TaskWrites $writes,
        private readonly TaskAccess $access,
    ) {}

    /**
     * @param  list<string>  $blockerIds  the whole new set
     * @return list<array{id: string, title: string, completed: bool, due_on: string|null}>
     */
    public function set(WorkspaceContext $context, string $taskId, array $blockerIds): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $blockerIds): array {
            [$task, $role] = $this->writes->find($context, $taskId);
            $this->writes->requireEdit($role);
            $blockerIds = array_values(array_unique($blockerIds));
            if (count($blockerIds) > self::MAX || in_array($taskId, $blockerIds, true) || count($this->access->visibleIds($context, $blockerIds)) !== count($blockerIds)) {
                throw ValidationException::withMessages(['blocker_ids' => 'errors.dependency_invalid']);
            }
            $db = $this->writes->db;
            // Serialise changes to the graph of this workspace: two requests cannot close a circle together.
            $db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:dependencies:'.$context->workspaceId]);
            $had = $db->table('task_dependencies')->where('task_id', $taskId)->pluck('blocker_id')->map(fn ($id): string => trim((string) $id))->all();
            $add = array_values(array_diff($blockerIds, $had));
            if ($add !== [] && $this->reaches($add, $taskId)) {
                throw ValidationException::withMessages(['blocker_ids' => 'errors.dependency_circle']);
            }
            // The person chose among what they see: a blocker hidden from them (someone else's
            // private task) was never theirs to drop, so it stays.
            $remove = array_values(array_diff($this->access->visibleIds($context, $had), $blockerIds));
            if ($add === [] && $remove === []) {
                return $this->of($context, $taskId);
            }
            $db->table('task_dependencies')->where('task_id', $taskId)->whereIn('blocker_id', $remove)->delete();
            foreach ($add as $blockerId) {
                $db->table('task_dependencies')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'blocker_id' => $blockerId, 'created_by' => $context->sub, 'created_at' => now()]);
            }
            $this->writes->record($context, 'updated', $task->id, ['waiting_on' => count($had)], ['waiting_on' => count($blockerIds)]);

            return $this->of($context, $taskId);
        });
    }

    /**
     * The tasks this one waits on — only the ones the person may see.
     *
     * @return list<array{id: string, title: string, completed: bool, due_on: string|null}>
     */
    public function of(WorkspaceContext $context, string $taskId): array
    {
        if ($this->access->roleForId($context, $taskId) === null) {
            throw new ResourceNotFound;
        }
        $db = $this->writes->db;
        $ids = $db->table('task_dependencies')->where('task_id', $taskId)->pluck('blocker_id')->map(fn ($id): string => trim((string) $id))->all();
        $visible = $this->access->visibleIds($context, $ids);

        return $db->table('tasks')->whereIn('id', $visible)->orderBy('completed_at')->orderBy('title')->get(['id', 'title', 'completed_at', 'due_on', 'due_at'])
            ->map(fn (object $t): array => ['id' => trim((string) $t->id), 'title' => (string) $t->title, 'completed' => $t->completed_at !== null, 'due_on' => $t->due_on !== null ? substr((string) $t->due_on, 0, 10) : ($t->due_at !== null ? substr((string) $t->due_at, 0, 10) : null)])->all();
    }

    /**
     * Does any of $from (already) wait — directly or through others — on $target?
     *
     * @param  list<string>  $from
     */
    private function reaches(array $from, string $target): bool
    {
        $found = $this->writes->db->selectOne(
            'with recursive chain(id) as (
                 select blocker_id from task_dependencies where task_id = any(?::char(26)[])
                 union
                 select d.blocker_id from task_dependencies d join chain c on d.task_id = c.id
             ) select 1 as hit from chain where id = ? limit 1',
            ['{'.implode(',', $from).'}', $target],
        );

        return $found !== null || in_array($target, $from, true);
    }
}
