<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.2a (Figma 182:28632, rule 2): who may be assigned to a task of this project — the workspace's
 * members who can see it (in a private project: its members only), by the same rule as
 * TaskAssignees::check. Only for someone who may assign there (editor and up); others 403, and a
 * project they cannot see is 404.
 */
final class AssignableMembers
{
    public function __construct(
        private readonly ProjectAccess $projects,
        private readonly WorkspaceMembers $members,
    ) {}

    /** @return list<string> subs */
    public function of(WorkspaceContext $context, string $projectId): array
    {
        $role = $this->projects->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canEditTasks()) {
            throw new Forbidden;
        }

        $out = [];
        foreach ($this->members->handle($context) as $member) {
            $scoped = WorkspaceContext::scoped($member['sub'], (string) $context->workspaceId, $member['role']);
            if ($this->projects->rolesFor($scoped, [$projectId]) !== []) {
                $out[] = $member['sub'];
            }
        }

        return $out;
    }
}
