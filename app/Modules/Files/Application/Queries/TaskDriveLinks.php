<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.8 G1: a task's Drive links as the panel lists them, and whether this person can link from Drive
 * here now. Only for someone who sees the task (rule 2). With Drive turned off they stay plain links.
 */
final class TaskDriveLinks
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly ProfileNames $names,
        private readonly CloudDriveLinker $linker,
        private readonly WorkspaceIntegrations $integrations,
    ) {}

    /** @return list<array<string, mixed>> */
    public function handle(WorkspaceContext $context, string $taskId): array
    {
        $role = $this->tasks->roleForId($context, $taskId) ?? throw new ResourceNotFound;
        $rows = $this->db->table('drive_links')->where('task_id', $taskId)->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->limit(500)->get();
        $people = $this->names->of($rows->pluck('linked_by')->map(fn ($s): string => (string) $s)->all());

        return $rows->map(fn (object $l): array => [
            'id' => (string) $l->id,
            'provider' => (string) $l->provider,
            'kind' => (string) $l->kind,
            'name' => (string) $l->name,
            'mime' => (string) $l->mime,
            'web_view_link' => (string) $l->web_view_link,
            'linked_by' => ['sub' => (string) $l->linked_by, 'name' => $people[(string) $l->linked_by] ?? ''],
            'created_at' => (new \DateTimeImmutable((string) $l->created_at))->format(DATE_ATOM),
            'can' => ['remove' => $context->sub === $l->linked_by || $role->canEditTasks()],
        ])->all();
    }

    /**
     * The attach menu's Drive item: shown when the workspace turned Drive on; usable when Google is set
     * up on this server (available) — the picker then connects the account on first use.
     *
     * @return array{enabled: bool, available: bool, connected: bool}
     */
    public function meta(WorkspaceContext $context): array
    {
        $enabled = $this->integrations->of((string) $context->workspaceId, 'google_drive')['enabled'];
        $connected = $this->db->table('oauth_connections')->where('sub', $context->sub)->where('provider', $this->linker->provider())->whereNull('revoked_at')->exists();

        return ['enabled' => $enabled, 'available' => $this->linker->available(), 'connected' => $connected];
    }
}
