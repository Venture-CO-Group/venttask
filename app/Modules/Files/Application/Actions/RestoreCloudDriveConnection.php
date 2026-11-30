<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of disconnecting the Google account (rule 4): only for the person who did it. */
final class RestoreCloudDriveConnection implements Undoable
{
    public function __construct(private readonly CloudDriveConnections $connections) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        if (($payload['sub'] ?? null) !== $context->sub) {
            throw new ResourceNotFound;
        }
        $this->connections->restore($context, (string) $payload['connection_id']);
    }
}
