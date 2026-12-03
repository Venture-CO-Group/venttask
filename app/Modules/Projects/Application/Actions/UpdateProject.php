<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectView;
use App\Modules\Projects\Application\Queries\Sidebar;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Events\ProjectMadePrivate;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\Models\ProjectFolder;
use App\Modules\Projects\Domain\ProjectColor;
use App\Modules\Projects\Domain\ProjectCopyRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/** Settings and archiving (spec 7.1, 8.5); project admins only; If-Match (rule 7). */
final class UpdateProject
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    /** @param  array<string, mixed>  $changes  validated: name, color, icon, visibility, default_view, member_default_role, archived, folder_id */
    public function handle(WorkspaceContext $context, string $projectId, int $expectedVersion, array $changes): Project
    {
        return $this->db->transaction(function () use ($context, $projectId, $expectedVersion, $changes): Project {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->first();
            $role = $project === null ? null : $this->access->roleFor($context, $projectId, ignoreArchive: true);
            if ($project === null || $role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canManage()) {
                throw new Forbidden;
            }
            if ($project->version !== $expectedVersion) {
                throw new VersionConflict(ProjectView::of($project, $this->access->roleFor($context, $projectId)), $project->version);
            }

            // N4: folders are the workspace's — only owners and admins move a project between them.
            if (array_key_exists('folder_id', $changes)) {
                if (! Sidebar::canManageFolders($context)) {
                    throw new Forbidden;
                }
                if ($changes['folder_id'] !== null && ! ProjectFolder::query()->whereKey($changes['folder_id'])->exists()) {
                    throw ValidationException::withMessages(['folder_id' => [__('validation.exists', ['attribute' => 'folder_id'])]]);
                }
            }

            // Closing review (security #3): a copy of a private project stays private.
            if (($changes['visibility'] ?? null) === 'workspace' && $project->visibility !== 'workspace' && (bool) $project->duplicated_from_private) {
                throw ProjectCopyRefused::staysPrivate();
            }
            if (array_key_exists('color', $changes)) {
                $changes['color'] = ProjectColor::normalise($changes['color']); // closing review I3: /v1 values → the ten tokens
            }
            $before = $project->only(array_keys($changes));
            if (array_key_exists('archived', $changes)) {
                $project->archived_at = $changes['archived'] ? ($project->archived_at ?? now()) : null;
                unset($changes['archived']);
                $before['archived'] = $project->getOriginal('archived_at') !== null;
            }
            $project->fill($changes);
            $project->version++;
            $project->save();

            $after = $project->only(array_keys($changes)) + ['archived' => $project->archived_at !== null];
            $this->audit->record('project.updated', $context->workspaceId, 'project', $project->id, $before, $after, $context->sub);
            // M7.11: a visibility change may take the project's tasks away from someone (realtime revoke).
            $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
            $this->outbox->record(new ProjectChanged('updated', (string) $context->workspaceId, $project->id, $context->sub, '', array_map('strval', $changed)));
            // M7.9: made private → its public board link is revoked in this transaction (no revival).
            if (($before['visibility'] ?? null) === 'workspace' && $project->visibility === 'private') {
                event(new ProjectMadePrivate((string) $context->workspaceId, $project->id, $context->sub));
            }

            return $project;
        });
    }
}
