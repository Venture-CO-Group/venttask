<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a label (rule 4): it is back on the tasks that had it. */
final class RestoreLabel implements Undoable
{
    public function __construct(private readonly ManageLabels $labels) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->labels->restore($context, (string) $payload['label_id']);
    }
}
