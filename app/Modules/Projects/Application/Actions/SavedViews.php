<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\SavedViewData;
use App\Modules\Projects\Domain\SavedViewRefused;
use App\Modules\Projects\Http\Requests\SavedViewRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M7.3 (Figma 167:26610 dev notes 1–4): saving, updating (If-Match, rule 7), reordering (fractional
 * position, ADR-0004), renaming and deleting (Undo, rule 4) a saved view. Writes of one project's
 * views are serialised (advisory lock), so two reorders never land on one key and the limits hold.
 * Every write is audited (ids, name, type, sharing — the config only as its size).
 */
final class SavedViews
{
    /** Personal views per person per project; shared views per project. */
    public const MAX = 50;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly SavedViewData $views,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  array{name: string, view_type: string, config: array<string, mixed>, shared?: bool}  $input  validated SavedViewRequest::creating()
     * @return array<string, mixed>
     */
    public function create(WorkspaceContext $context, string $projectId, array $input): array
    {
        return $this->db->transaction(function () use ($context, $projectId, $input): array {
            $role = $this->access->roleFor($context, $projectId) ?? throw new ResourceNotFound;
            $shared = (bool) ($input['shared'] ?? false);
            if (! ($shared ? SavedViewData::canSaveShared($context, $role) : SavedViewData::canSavePersonal($context, $role))) {
                throw new Forbidden;
            }
            $this->lock($projectId);
            $siblings = $this->siblings($projectId, $shared, $context->sub);
            if ((clone $siblings)->count() >= self::MAX) {
                throw SavedViewRefused::limit(self::MAX);
            }
            $id = (string) Str::ulid();
            $this->db->table('saved_views')->insert([
                'id' => $id,
                'workspace_id' => $context->workspaceId,
                'project_id' => $projectId,
                'owner_sub' => $context->sub,
                'name' => self::name($input['name']),
                'view_type' => $input['view_type'],
                'config' => self::json($input['config']),
                'shared' => $shared,
                'position' => Positions::place($siblings, null, null),
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            [$row] = $this->views->find($context, $id);
            $this->record($context, 'saved_view.created', $row, null);

            return $this->views->present($context, $role, $row);
        });
    }

    /**
     * @param  array{name?: string, view_type?: string, config?: array<string, mixed>, after_id?: string|null, before_id?: string|null}  $changes
     * @return array<string, mixed>
     */
    public function update(WorkspaceContext $context, string $id, int $version, array $changes): array
    {
        return $this->db->transaction(function () use ($context, $id, $version, $changes): array {
            [$row] = $this->views->find($context, $id);
            $this->lock((string) $row->project_id);
            [$row, $role] = $this->views->find($context, $id, lock: true);
            if (! SavedViewData::canEdit($context, $role, $row)) {
                throw new Forbidden;
            }
            if ((int) $row->version !== $version) {
                throw new VersionConflict($this->views->present($context, $role, $row), (int) $row->version);
            }
            $update = ['version' => (int) $row->version + 1, 'updated_at' => now()];
            if (isset($changes['name'])) {
                $update['name'] = self::name($changes['name']);
            }
            if (isset($changes['view_type'])) {
                $update['view_type'] = $changes['view_type'];
                // M7.4: a table turned into another type drops the table-only settings it would hold unseen.
                if ($changes['view_type'] !== 'table' && ! array_key_exists('config', $changes)) {
                    $kept = json_decode((string) $row->config, true);
                    $update['config'] = self::json(array_diff_key(is_array($kept) ? $kept : [], array_flip(['columns', 'widths', 'table_sort'])));
                }
            }
            if (array_key_exists('config', $changes)) {
                // M7.5: the timeline's keys only on a timeline view (the request may not name the type).
                $type = $changes['view_type'] ?? (string) $row->view_type;
                foreach (SavedViewRequest::TIMELINE_KEYS as $key) {
                    if ($type !== 'timeline' && array_key_exists($key, (array) $changes['config'])) {
                        throw ValidationException::withMessages(["config.{$key}" => 'errors.validation_failed']);
                    }
                }
                $update['config'] = self::json((array) $changes['config']);
            }
            if (($changes['after_id'] ?? null) !== null || ($changes['before_id'] ?? null) !== null) {
                $siblings = $this->siblings((string) $row->project_id, (bool) $row->shared, (string) $row->owner_sub)->where('id', '<>', $id);
                $update['position'] = Positions::place($siblings, $changes['after_id'] ?? null, $changes['before_id'] ?? null);
            }
            $this->db->table('saved_views')->where('id', $id)->update($update);
            [$after] = $this->views->find($context, $id);
            $this->record($context, 'saved_view.updated', $after, $row);

            return $this->views->present($context, $role, $after);
        });
    }

    public function delete(WorkspaceContext $context, string $id): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $id): IssuedUndo {
            [$row, $role] = $this->views->find($context, $id, lock: true);
            if (! SavedViewData::canEdit($context, $role, $row)) {
                throw new Forbidden;
            }
            $this->db->table('saved_views')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
            $this->record($context, 'saved_view.deleted', null, $row);

            return $this->undo->issue(RestoreSavedView::class, ['id' => trim((string) $row->id)]);
        });
    }

    public function restore(WorkspaceContext $context, string $id): void
    {
        $this->db->transaction(function () use ($context, $id): void {
            [$row] = $this->views->find($context, $id, trashed: true);
            $this->lock((string) $row->project_id);
            [$row, $role] = $this->views->find($context, $id, trashed: true, lock: true);
            if (! SavedViewData::canEdit($context, $role, $row)) {
                throw new Forbidden;
            }
            if ($this->siblings((string) $row->project_id, (bool) $row->shared, (string) $row->owner_sub)->count() >= self::MAX) {
                throw SavedViewRefused::limit(self::MAX);
            }
            $this->db->table('saved_views')->where('id', $id)->update(['deleted_at' => null, 'updated_at' => now()]);
            [$after] = $this->views->find($context, $id);
            $this->record($context, 'saved_view.restored', $after, null);
        });
    }

    /** One list: a person's personal views in a project, or the project's shared ones. */
    private function siblings(string $projectId, bool $shared, string $ownerSub): Builder
    {
        return $this->db->table('saved_views')->where('project_id', $projectId)->whereNull('deleted_at')
            ->where('shared', $shared)
            ->when(! $shared, fn (Builder $q) => $q->where('owner_sub', $ownerSub));
    }

    private function lock(string $projectId): void
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:saved_views:'.$projectId]);
    }

    private static function name(string $name): string
    {
        return mb_substr(trim($name), 0, 60);
    }

    /** @param  array<string, mixed>  $config */
    private static function json(array $config): string
    {
        return json_encode((object) $config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function record(WorkspaceContext $context, string $action, ?object $after, ?object $before): void
    {
        $shape = fn (?object $row): ?array => $row === null ? null : [
            'project_id' => trim((string) $row->project_id),
            'name' => (string) $row->name,
            'view_type' => (string) $row->view_type,
            'shared' => (bool) $row->shared,
            'position' => (string) $row->position,
            'config_bytes' => strlen((string) $row->config),
        ];
        $subject = trim((string) ($after ?? $before)?->id);
        $this->audit->record($action, $context->workspaceId, 'saved_view', $subject, $shape($before), $shape($after), $context->sub);
    }
}
