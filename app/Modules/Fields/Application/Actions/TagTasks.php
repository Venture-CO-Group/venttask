<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Fields\Domain\Events\TaskFieldsChanged;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\TaskVersions;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A task's labels (spec 8.1): whoever may edit the task sets them; the timeline says what changed. */
final class TagTasks
{
    public const MAX = 20;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly ActivityLog $activities,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly TaskVersions $versions,
    ) {}

    /**
     * Rule 7 (M6.3): with If-Match a stale version is 409 with the task as it is now; a change bumps
     * the task's version (the answer carries the new one).
     *
     * @param  list<string>  $labelIds  the whole new set
     * @return array{labels: list<array{id: string, name: string, color: string}>, version: int}
     */
    public function set(WorkspaceContext $context, string $taskId, array $labelIds, ?int $ifMatch = null): array
    {
        $role = $this->tasks->roleForId($context, $taskId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canEditTasks()) {
            throw new Forbidden;
        }
        $labelIds = array_values(array_unique($labelIds));
        $labels = $this->db->table('labels')->whereIn('id', $labelIds)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'color']);
        if ($labels->count() !== count($labelIds) || count($labelIds) > self::MAX) {
            throw ValidationException::withMessages(['label_ids' => 'errors.labels_unknown']);
        }

        return $this->db->transaction(function () use ($context, $taskId, $labelIds, $labels, $ifMatch): array {
            $version = $this->versions->lock($context, $taskId, $ifMatch);
            $before = $this->db->table('task_labels as tl')->join('labels as l', 'l.id', '=', 'tl.label_id')->where('tl.task_id', $taskId)
                ->whereNull('l.deleted_at')->orderBy('l.name')->get(['l.id', 'l.name']);
            $had = $before->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
            $remove = array_diff($had, $labelIds);
            $add = array_diff($labelIds, $had);
            if ($remove === [] && $add === []) {
                return ['labels' => $this->shape($labels->all()), 'version' => $version];
            }
            $this->db->table('task_labels')->where('task_id', $taskId)->whereIn('label_id', $remove)->delete();
            foreach ($add as $labelId) {
                $this->db->table('task_labels')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'label_id' => $labelId, 'created_at' => now()]);
            }
            $names = ['before' => $before->pluck('name')->all(), 'after' => $labels->pluck('name')->all()];
            $this->activities->record($context, $taskId, 'labels', ['labels' => $names['before']], ['labels' => $names['after']]);
            $this->audit->record('task.labels_changed', $context->workspaceId, 'task', $taskId, ['labels' => $had], ['labels' => $labelIds], $context->sub);
            $this->outbox->record(new TaskFieldsChanged('labels', (string) $context->workspaceId, $taskId, $context->sub));

            return ['labels' => $this->shape($labels->all()), 'version' => $this->versions->bump($taskId)];
        });
    }

    /**
     * @param  array<int, object>  $labels
     * @return list<array{id: string, name: string, color: string}>
     */
    private function shape(array $labels): array
    {
        return array_values(array_map(fn (object $l): array => ['id' => trim((string) $l->id), 'name' => (string) $l->name, 'color' => (string) $l->color], $labels));
    }
}
