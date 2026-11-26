<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The reverse of a destructive Action (ADR-0005). Runs inside the original workspace's scope. */
interface Undoable
{
    /**
     * @param  array<string, mixed>  $payload  what the Action stored when it issued the token
     * @param  WorkspaceContext  $context  scoped to the token's workspace with the user's role *now*:
     *                                     check the Policy again, a role may have changed in 60 s
     */
    public function undo(array $payload, WorkspaceContext $context): void;
}
