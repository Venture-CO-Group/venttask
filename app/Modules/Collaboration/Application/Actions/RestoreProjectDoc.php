<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** M6.6 E2: the Undo of deleting a page (rule 4) — it comes back with its subpages. */
final class RestoreProjectDoc implements Undoable
{
    public function __construct(private readonly ProjectDocs $docs) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->docs->undelete($context, (string) $payload['project_id'], array_values(array_map('strval', (array) $payload['ids'])));
    }
}
