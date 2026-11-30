<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Contracts\TaskVersions;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** TaskVersions on the tasks table: SELECT … FOR UPDATE, then version = version + 1. */
final class DatabaseTaskVersions implements TaskVersions
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskView $view,
        private readonly TaskAccess $access,
    ) {}

    public function lock(WorkspaceContext $context, string $taskId, ?int $expected): int
    {
        // The caller checked the task is visible (404 first); the row lock serialises concurrent writes.
        $version = $this->db->table('tasks')->where('id', $taskId)->lockForUpdate()->value('version');
        if ($version === null) {
            throw new ResourceNotFound;
        }
        if ($expected !== null && (int) $version !== $expected) {
            $task = Task::query()->withoutGlobalScope('visible')->whereKey($taskId)->firstOrFail();
            throw new VersionConflict($this->view->of($task, $this->access->roleFor($context, $task), $context), (int) $version);
        }

        return (int) $version;
    }

    public function bump(string $taskId): int
    {
        $row = $this->db->selectOne('update tasks set version = version + 1, updated_at = now() where id = ? returning version', [$taskId]);

        return (int) ($row->version ?? 0);
    }
}
