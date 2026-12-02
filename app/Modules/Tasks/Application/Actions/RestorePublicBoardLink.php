<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.9: the Undo of regenerating or turning off a public board link (rule 4) — the previous URL
 * works again and the one made in its place stops at once. The project admin's right is checked again.
 */
final class RestorePublicBoardLink implements Undoable
{
    public function __construct(private readonly ManagePublicBoardLinks $links) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->links->restore($context, (string) $payload['project_id'], (string) $payload['restore']);
    }
}
