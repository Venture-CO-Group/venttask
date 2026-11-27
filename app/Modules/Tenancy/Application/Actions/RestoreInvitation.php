<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of revoking an invitation (rule 4): pending again, the same link works again. */
final class RestoreInvitation implements Undoable
{
    public function __construct(private readonly Invitations $invitations) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->invitations->restore($context, (string) $payload['invitation_id']);
    }
}
