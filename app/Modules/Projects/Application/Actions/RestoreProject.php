<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** Brings a project back from the trash — the Undo of DeleteProject and the trash's Restore. */
final class RestoreProject implements Undoable
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->handle($context, (string) $payload['project_id']);
    }

    public function handle(WorkspaceContext $context, string $projectId): Project
    {
        return $this->db->transaction(function () use ($context, $projectId): Project {
            $project = Project::onlyTrashed()->whereKey($projectId)->lockForUpdate()->first();
            $role = $project === null ? null : $this->access->roleFor($context, $projectId, withTrashed: true, ignoreArchive: true);
            if ($project === null || $role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canManage()) {
                throw new Forbidden;
            }

            $project->restore();
            $project->deleted_by = null;
            $project->save();

            $this->audit->record('project.restored', $context->workspaceId, 'project', $project->id, null, ['name' => $project->name], $context->sub);
            $this->outbox->record(new ProjectChanged('restored', (string) $context->workspaceId, $project->id, $context->sub));

            return $project;
        });
    }
}
