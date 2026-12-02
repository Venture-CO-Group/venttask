<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Files\Domain\Contracts\DocFileBytes;
use App\Modules\Files\Domain\Contracts\PostFileBytes;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tasks\Domain\Events\TrashPurged;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * The trash is kept 30 days (spec 8.5), then deleted for good — per workspace, inside its scope,
 * audited (actor system:trash) and announced through the outbox. A purged project takes the tasks
 * that were only in it; tasks also in other projects stay there. Subtasks go with their parent.
 * Rows are locked and re-checked, so a restore racing the purge wins or waits, never loses data.
 */
final class PurgeTrash
{
    public const ACTOR = 'system:trash';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly HardDeleteTasks $hard,
        private readonly PostFileBytes $postFiles,
        private readonly DocFileBytes $docFiles,
    ) {}

    /** @return array{projects: int, project_only_tasks: int, tasks: int} */
    public function workspace(string $workspaceId, DateTimeInterface $cutoff): array
    {
        return $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($workspaceId, $cutoff): array {
            $projects = array_map('strval', $this->db->table('projects')
                ->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff)
                ->lockForUpdate()->pluck('id')->all());
            $list = '{'.implode(',', $projects).'}';

            // The attachments' bytes are released with the rows (HardDeleteTasks): "for good" means both.
            $projectOnly = $projects === [] ? [] : $this->hard->handle(array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
                'select t.id from tasks t
                 where exists (select 1 from project_tasks pt where pt.task_id = t.id and pt.project_id = any(?::char(26)[]))
                   and not exists (select 1 from project_tasks pt where pt.task_id = t.id and pt.project_id <> all(?::char(26)[]))
                 for update',
                [$list, $list],
            )));
            // Closing review B2: the posts' files go with the projects (cascade) — their bytes too.
            $this->postFiles->releaseProjects($projects);
            // M7.2 (c): and the docs' images and attachments.
            $this->docFiles->releaseProjects($projects);
            $purgedProjects = $projects === [] ? 0 : $this->db->table('projects')->whereIn('id', $projects)
                ->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff)->delete();
            $tasks = $this->hard->handle(array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
                'select id from tasks where deleted_at is not null and deleted_at < ? for update',
                [$cutoff],
            )));

            if ($projects !== [] || $tasks !== [] || $projectOnly !== []) {
                $taskIds = [...$projectOnly, ...$tasks];
                $this->audit->record('trash.purged', $workspaceId, 'workspace', $workspaceId, null, [
                    'project_ids' => $projects, 'task_ids' => $taskIds,
                ], self::ACTOR);
                $this->outbox->record(new TrashPurged($workspaceId, $projects, $taskIds));
            }

            return ['projects' => $purgedProjects, 'project_only_tasks' => count($projectOnly), 'tasks' => count($tasks)];
        });
    }

    /**
     * The workspaces with expired trash. Needs a connection that sees every workspace (the
     * command passes the owner role's); the purge itself then runs scoped, as the app role.
     *
     * @return list<string>
     */
    public static function workspacesWithExpiredTrash(ConnectionInterface $owner, DateTimeInterface $cutoff): array
    {
        return array_map(fn (object $r): string => (string) $r->workspace_id, $owner->select(
            'select workspace_id from projects where deleted_at < ? union select workspace_id from tasks where deleted_at < ?',
            [$cutoff, $cutoff],
        ));
    }
}
