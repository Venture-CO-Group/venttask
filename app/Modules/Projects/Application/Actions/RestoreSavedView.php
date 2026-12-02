<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a saved view (M7.3, rule 4): it is back in the Views menu, in its place. */
final class RestoreSavedView implements Undoable
{
    public function __construct(private readonly SavedViews $views) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->views->restore($context, (string) $payload['id']);
    }
}
