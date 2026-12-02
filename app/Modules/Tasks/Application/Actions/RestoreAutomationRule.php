<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting an automation rule (rule 4): it comes back as it was, with its run log. */
final class RestoreAutomationRule implements Undoable
{
    public function __construct(private readonly ManageAutomations $rules) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->rules->restore($context, (string) $payload['rule_id']);
    }
}
