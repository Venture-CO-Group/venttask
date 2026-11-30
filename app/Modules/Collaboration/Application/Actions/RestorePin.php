<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a proofing pin (rule 4): it comes back with its thread. */
final class RestorePin implements Undoable
{
    public function __construct(private readonly ProofPins $pins) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->pins->restore($context, (string) $payload['pin_id']);
    }
}
