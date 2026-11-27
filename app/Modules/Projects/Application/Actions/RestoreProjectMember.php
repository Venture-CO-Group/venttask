<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of taking someone out of a project (rule 4): back with the role they had. */
final class RestoreProjectMember implements Undoable
{
    public function __construct(private readonly ManageProjectMembers $members) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->members->set($context, (string) $payload['project_id'], (string) $payload['sub'], (string) $payload['role']);
    }
}
