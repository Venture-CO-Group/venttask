<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Filter, sort, group, collapsed sections and board scroll — per person and per project (M1.2).
 * A personal setting: not audited (it changes nobody's data), anyone who sees the project may save it.
 */
final class SaveViewPreferences
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $preferences  validated ViewPreferencesRequest
     * @return array<string, mixed>
     */
    public function handle(WorkspaceContext $context, string $projectId, array $preferences): array
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }

        $json = json_encode($preferences, JSON_THROW_ON_ERROR);
        $this->db->statement(
            'insert into view_preferences (id, workspace_id, project_id, sub, preferences, created_at, updated_at)
             values (?, ?, ?, ?, ?::jsonb, now(), now())
             on conflict (project_id, sub) do update set preferences = excluded.preferences, updated_at = now()',
            [(string) Str::ulid(), $context->workspaceId, $projectId, $context->sub, $json],
        );

        return $preferences;
    }

    /** @return array<string, mixed> the saved preferences, or {} */
    public function get(WorkspaceContext $context, string $projectId): array
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        $json = $this->db->table('view_preferences')->where('project_id', $projectId)->where('sub', $context->sub)->value('preferences');
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? $data : [];
    }
}
