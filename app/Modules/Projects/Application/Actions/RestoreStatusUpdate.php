<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a status update (M6.3 N6, dev note 2): it returns, with the status it gives. */
final class RestoreStatusUpdate implements Undoable
{
    public function __construct(private readonly StatusUpdates $updates) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->updates->restore($context, (string) $payload['id'], (string) $payload['project_id']);
    }
}
