<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of removing a Drive link from a task (rule 4). */
final class RestoreDriveLink implements Undoable
{
    public function __construct(private readonly DriveLinks $links) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->links->restore($context, (string) $payload['link_id']);
    }
}
