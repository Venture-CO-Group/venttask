<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Files\Domain\Contracts\DocFileBytes;
use App\Modules\Files\Domain\Contracts\PostFileBytes;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Domain\Events\TrashPurged;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Deleting from the trash for good (spec 8.5, Figma 116:5931) — irreversible, so the client asks
 * first (rule 4). One task: whoever may edit it. One project: its admins. Emptying the trash:
 * workspace owners and admins, and only what they can see — nobody's private tasks but their own.
 * Only rows that are in the trash are ever touched.
 */
final class EmptyTrash
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskWrites $writes,
        private readonly ProjectAccess $projects,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly HardDeleteTasks $hard,
        private readonly PostFileBytes $postFiles,
        private readonly DocFileBytes $docFiles,
    ) {}

    public function task(WorkspaceContext $context, string $taskId): void
    {
        $this->db->transaction(function () use ($context, $taskId): void {
            [$task, $role] = $this->writes->find($context, $taskId, trashed: true);
            $this->writes->requireEdit($role);
            $this->purge($context, [], $this->deleteBatch($task));
        });
    }

    public function project(WorkspaceContext $context, string $projectId): void
    {
        $this->db->transaction(function () use ($context, $projectId): void {
            [$sql, $bindings] = $this->projects->manageableSql($context, 'p');
            $found = $this->db->selectOne("select p.id from projects p where p.id = ? and p.deleted_at is not null and {$sql} for update", [$projectId, ...$bindings]);
            if ($found === null) {
                throw new ResourceNotFound;
            }
            $this->purge($context, [$projectId], $this->deleteProjects([$projectId]));
        });
    }

    /** @return array{projects: int, tasks: int} */
    public function everything(WorkspaceContext $context): array
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context): array {
            $projects = array_map(fn ($id): string => trim((string) $id), $this->db->table('projects')->whereNotNull('deleted_at')->lockForUpdate()->pluck('id')->all());
            $taskIds = $this->deleteProjects($projects);
            // Visible trashed tasks only (the model's scope): another person's private task is not theirs to purge.
            foreach (Task::onlyTrashed()->lockForUpdate()->get() as $task) {
                $taskIds = [...$taskIds, ...$this->deleteBatch($task)];
            }
            $this->purge($context, $projects, array_values(array_unique($taskIds)));

            return ['projects' => count($projects), 'tasks' => count(array_unique($taskIds))];
        });
    }

    /**
     * The task and what was deleted with it (its subtasks), if still in the trash — files included.
     *
     * @return list<string>
     */
    private function deleteBatch(Task $task): array
    {
        return $this->hard->handle(array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
            'select id from tasks where deleted_at is not null and (id = ? or (deleted_batch is not null and deleted_batch = ?)) for update',
            [$task->id, $task->deleted_batch],
        )));
    }

    /**
     * Trashed projects and the tasks that lived only in them (tasks also in other projects stay).
     *
     * @param  list<string>  $projectIds
     * @return list<string> the purged tasks
     */
    private function deleteProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $list = '{'.implode(',', $projectIds).'}';
        $tasks = $this->hard->handle(array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
            'select t.id from tasks t
             where exists (select 1 from project_tasks pt where pt.task_id = t.id and pt.project_id = any(?::char(26)[]))
               and not exists (select 1 from project_tasks pt where pt.task_id = t.id and pt.project_id <> all(?::char(26)[]))
             for update',
            [$list, $list],
        )));
        // Closing review B2: the posts' files go with the projects (cascade) — their bytes too.
        $this->postFiles->releaseProjects($projectIds);
        // M7.2 (c): and the docs' images and attachments.
        $this->docFiles->releaseProjects($projectIds);
        $this->db->table('projects')->whereIn('id', $projectIds)->whereNotNull('deleted_at')->delete();

        return $tasks;
    }

    /**
     * @param  list<string>  $projectIds
     * @param  list<string>  $taskIds
     */
    private function purge(WorkspaceContext $context, array $projectIds, array $taskIds): void
    {
        if ($projectIds === [] && $taskIds === []) {
            return;
        }
        $this->audit->record('trash.purged', $context->workspaceId, 'workspace', $context->workspaceId, null, ['project_ids' => $projectIds, 'task_ids' => $taskIds], $context->sub);
        $this->outbox->record(new TrashPurged((string) $context->workspaceId, $projectIds, $taskIds));
    }
}
