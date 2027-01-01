<?php

declare(strict_types=1);

namespace App\Modules\Projects\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Contracts\ProjectImports;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseProjectImports implements ProjectImports
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    public function create(WorkspaceContext $context, string $name, string $visibility, string $description = ''): string
    {
        $id = (string) Str::ulid();
        $this->db->table('projects')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'name' => mb_substr(trim($name) !== '' ? trim($name) : '—', 0, 120),
            'description' => trim($description) === '' ? null : mb_substr(trim($description), 0, 500),
            'visibility' => $visibility === 'private' ? 'private' : 'workspace', 'default_view' => 'list', 'member_default_role' => 'editor',
            'template' => 'blank', 'created_by' => $context->sub, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->db->table('project_members')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'project_id' => $id, 'sub' => $context->sub, 'role' => ProjectRole::Admin->value, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('project.created', $context->workspaceId, 'project', $id, null, ['via' => 'import'], $context->sub);
        // M7.7 (rule 8): an import's project is never announced to webhooks.
        $this->outbox->record(new ProjectChanged('created', (string) $context->workspaceId, $id, $context->sub, cause: CausedEvent::IMPORT));

        return $id;
    }

    public function exists(string $projectId): bool
    {
        return $this->db->table('projects')->where('id', $projectId)->whereNull('deleted_at')->exists();
    }

    public function isPrivate(string $projectId): bool
    {
        return $this->db->table('projects')->where('id', $projectId)->value('visibility') === 'private';
    }

    public function canImportInto(WorkspaceContext $context, string $projectId): bool
    {
        return $this->access->roleFor($context, $projectId) === ProjectRole::Admin;
    }

    public function sections(WorkspaceContext $context, string $projectId, array $names): array
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:sections:'.$projectId]);
        $existing = $this->db->table('sections')->where('project_id', $projectId)->orderBy('position')->get(['id', 'name', 'position']);
        $ids = [];
        foreach ($existing as $section) {
            $ids[mb_strtolower((string) $section->name)] ??= (string) $section->id;
        }
        $last = $existing->last()?->position;
        $map = [];
        $created = [];
        foreach ($names as $name) {
            $key = mb_strtolower(trim($name));
            if (! isset($ids[$key])) {
                $last = FractionalIndex::between($last === null ? null : (string) $last, null);
                $ids[$key] = (string) Str::ulid();
                $this->db->table('sections')->insert(['id' => $ids[$key], 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'name' => mb_substr(trim($name), 0, 120), 'position' => $last, 'created_at' => now(), 'updated_at' => now()]);
                $created[] = $ids[$key];
            }
            $map[$name] = $ids[$key];
        }
        if ($created !== []) {
            $this->outbox->record(new ProjectChanged('sections', (string) $context->workspaceId, $projectId, $context->sub));
        }

        return [$map, $created];
    }

    /** @param  list<string>  $projectIds */
    public function trash(WorkspaceContext $context, array $projectIds): void
    {
        if ($projectIds === []) {
            return;
        }
        $this->db->table('projects')->whereIn('id', $projectIds)->whereNull('deleted_at')->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
        foreach ($projectIds as $id) {
            $this->audit->record('project.deleted', $context->workspaceId, 'project', $id, null, ['via' => 'import_undo'], $context->sub);
            $this->outbox->record(new ProjectChanged('deleted', (string) $context->workspaceId, $id, $context->sub));
        }
    }
}
