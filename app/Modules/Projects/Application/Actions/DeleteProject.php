<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** Moves a project to the trash for 30 days (spec 8.5), with an Undo (rule 4, ADR-0005). */
final class DeleteProject
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
    ) {}

    public function handle(WorkspaceContext $context, string $projectId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $projectId): IssuedUndo {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->first();
            $role = $project === null ? null : $this->access->roleFor($context, $projectId, ignoreArchive: true);
            if ($project === null || $role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canManage()) {
                throw new Forbidden;
            }

            $project->deleted_by = $context->sub;
            $project->save();
            $project->delete();

            $this->audit->record('project.deleted', $context->workspaceId, 'project', $project->id, ['name' => $project->name], null, $context->sub);
            $this->outbox->record(new ProjectChanged('deleted', (string) $context->workspaceId, $project->id, $context->sub));

            return $this->undo->issue(RestoreProject::class, ['project_id' => $project->id]);
        });
    }
}
