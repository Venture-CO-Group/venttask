<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of turning the invite link off (rule 4): the same link works again. */
final class RestoreInviteLink implements Undoable
{
    public function __construct(private readonly InviteLinks $links) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->links->restore($context, (string) $payload['link_id']);
    }
}
