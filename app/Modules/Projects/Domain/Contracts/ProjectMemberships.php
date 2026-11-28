<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/** Who belongs to which project (spec 5.2) — for other modules: invitations, removing a member. */
interface ProjectMemberships
{
    /** Adds (or changes the role of) a member of a project; says so on the outbox (search, realtime). */
    public function grant(WorkspaceContext $context, string $projectId, string $sub, string $role): void;

    /**
     * Makes someone a member if they are not one yet — an existing role is never lowered (the
     * import gives an assignee access to their task, nothing more). True if added.
     */
    public function ensureMember(WorkspaceContext $context, string $projectId, string $sub, string $role): bool;

    /** Takes the person out of one project. */
    public function revoke(WorkspaceContext $context, string $projectId, string $sub): void;

    /** Removes the person from every project of the workspace; returns how many they left. */
    public function forget(WorkspaceContext $context, string $sub): int;

    /** Projects the person is a project admin of. */
    public function adminOf(string $sub): int;

    /** @return array<string, int> sub → number of projects they belong to */
    public function counts(): array;
}
