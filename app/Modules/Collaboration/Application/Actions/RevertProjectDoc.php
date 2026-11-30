<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** M6.6 E2: the Undo of restoring a version — the page as it was before, as one more version. */
final class RevertProjectDoc implements Undoable
{
    public function __construct(private readonly ProjectDocs $docs) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->docs->revert($context, (string) $payload['doc_id'], (string) $payload['version_id']);
    }
}
