<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Tasks\Domain\Contracts\TaskLinks;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

final class DatabaseTaskLinks implements TaskLinks
{
    private const MAX = 50;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ActivityLog $activity,
    ) {}

    public function note(WorkspaceContext $context, string $sourceTaskId, array $taskIds): void
    {
        $ids = array_slice(array_values(array_diff(array_unique($taskIds), [$sourceTaskId])), 0, self::MAX);
        if ($ids === []) {
            return;
        }
        // Linked once is told once: the same link saved again (or in another comment) adds nothing.
        $told = $this->db->table('activities')->where('kind', 'task_ref')->whereIn('task_id', $ids)
            ->whereRaw("(data::jsonb -> 'after' ->> 'source') = ?", [$sourceTaskId])
            ->pluck('task_id')->map(fn ($id): string => (string) $id)->all();
        // Only tasks the author may see (the default scope): a link never tells anything to a stranger's task.
        $visible = Task::query()->whereIn('id', array_values(array_diff($ids, $told)))->pluck('id')->map(fn ($id): string => (string) $id)->all();
        foreach ($ids as $id) {
            if (in_array($id, $visible, true)) {
                $this->activity->record($context, $id, 'task_ref', null, ['source' => $sourceTaskId]);
            }
        }
    }
}
