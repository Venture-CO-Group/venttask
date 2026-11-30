<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a template (M6.5 T6, rule 4): it is back in the gallery and the menu. */
final class RestoreTemplate implements Undoable
{
    public function __construct(private readonly ManageTemplates $templates) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->templates->restore($context, (string) $payload['id']);
    }
}
