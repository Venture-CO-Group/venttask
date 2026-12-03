<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.7 (ADR-0021): a project as an outgoing webhook carries it — the /v1 shape (ProjectView) with the
 * rights of $context (the endpoint's creator, right now); null when they cannot see it (a private
 * project they are not in never leaves — rule 2). The viewer's own role is left out. Call inside the
 * workspace's scope.
 */
final class ProjectPayload
{
    public function __construct(private readonly ProjectAccess $access) {}

    /** @return array<string, mixed>|null */
    public function of(WorkspaceContext $context, string $projectId): ?array
    {
        $role = $this->access->roleFor($context, $projectId, ignoreArchive: true);
        $project = $role === null ? null : Project::query()->withoutGlobalScope('visible')->whereKey($projectId)->first();
        if ($project === null) {
            return null;
        }

        $view = ProjectView::of($project, $role);
        unset($view['role']);

        return $view;
    }
}
