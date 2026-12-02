<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.3 (Figma 167:26610): who sees and who writes a saved view, and its /v1 shape.
 * - a personal view exists for its owner only (anyone else: 404, like a foreign workspace's);
 * - a shared view for everyone who sees the project (rule 2: a private project's are 404 outside);
 * - writing a shared view is the project's editors' and up; a personal one its owner's; a workspace
 *   guest writes none (Dev note 4: shared views read-only, no save or manage).
 */
final class SavedViewData
{
    public const COLUMNS = ['id', 'project_id', 'owner_sub', 'name', 'view_type', 'config', 'shared', 'position', 'version', 'created_at', 'updated_at', 'deleted_at'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
    ) {}

    /**
     * The views a person sees in a project: their personal ones, then the shared ones, each by position.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{can_save_personal: bool, can_save_shared: bool}}
     */
    public function list(WorkspaceContext $context, string $projectId): array
    {
        $role = $this->access->roleFor($context, $projectId) ?? throw new ResourceNotFound;
        $rows = $this->db->table('saved_views')
            ->where('project_id', $projectId)->whereNull('deleted_at')
            ->where(function ($q) use ($context): void {
                $q->where('shared', true);
                if (! self::guest($context)) {
                    $q->orWhere('owner_sub', $context->sub);
                }
            })
            ->orderBy('shared')->orderBy('position')->orderBy('id')
            ->get(self::COLUMNS);

        return [
            'data' => $rows->map(fn (object $row): array => $this->present($context, $role, $row))->values()->all(),
            'meta' => ['can_save_personal' => self::canSavePersonal($context, $role), 'can_save_shared' => self::canSaveShared($context, $role)],
        ];
    }

    /**
     * A view the person may see, with their role in its project; 404 otherwise.
     *
     * @return array{0: object, 1: ProjectRole}
     */
    public function find(WorkspaceContext $context, string $id, bool $trashed = false, bool $lock = false): array
    {
        $query = $this->db->table('saved_views')->where('id', $id);
        $row = ($trashed ? $query->whereNotNull('deleted_at') : $query->whereNull('deleted_at'))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first(self::COLUMNS);
        if ($row === null) {
            throw new ResourceNotFound;
        }
        $role = $this->access->roleFor($context, (string) $row->project_id);
        if ($role === null || (! $row->shared && ($row->owner_sub !== $context->sub || self::guest($context)))) {
            throw new ResourceNotFound;
        }

        return [$row, $role];
    }

    /** @return array<string, mixed> the /v1 shape */
    public function present(WorkspaceContext $context, ProjectRole $role, object $row): array
    {
        $config = is_string($row->config) ? json_decode($row->config, true) : $row->config;

        return [
            'id' => trim((string) $row->id),
            'project_id' => trim((string) $row->project_id),
            'name' => (string) $row->name,
            'view_type' => (string) $row->view_type,
            'config' => (object) (is_array($config) ? $config : []),
            'shared' => (bool) $row->shared,
            'mine' => $row->owner_sub !== null && $row->owner_sub === $context->sub,
            'can_edit' => self::canEdit($context, $role, $row),
            'position' => (string) $row->position,
            'version' => (int) $row->version,
            'created_at' => self::iso($row->created_at),
            'updated_at' => self::iso($row->updated_at),
        ];
    }

    public static function canEdit(WorkspaceContext $context, ProjectRole $role, object $row): bool
    {
        if (self::guest($context)) {
            return false;
        }

        // A personal view: its owner, while they may comment there (a viewer, an archived project: read-only).
        return $row->shared ? $role->canEditTasks() : ($row->owner_sub === $context->sub && $role->canComment());
    }

    /** Commenters and up keep their own views (spec 23 M7.3); a viewer and a guest do not. */
    public static function canSavePersonal(WorkspaceContext $context, ProjectRole $role): bool
    {
        return ! self::guest($context) && $role->canComment();
    }

    public static function canSaveShared(WorkspaceContext $context, ProjectRole $role): bool
    {
        return ! self::guest($context) && $role->canEditTasks();
    }

    private static function guest(WorkspaceContext $context): bool
    {
        return $context->role === 'guest';
    }

    private static function iso(mixed $at): ?string
    {
        return $at === null ? null : (new \DateTimeImmutable((string) $at))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
