<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a form (rule 4): it comes back with the same link. */
final class RestoreForm implements Undoable
{
    public function __construct(private readonly ManageForms $forms) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->forms->restore($context, (string) $payload['form_id']);
    }
}
