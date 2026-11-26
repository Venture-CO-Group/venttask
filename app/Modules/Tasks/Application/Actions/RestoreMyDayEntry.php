<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of "remove from Today": back on the same day, in the same place (rule 4). */
final class RestoreMyDayEntry implements Undoable
{
    public function __construct(private readonly PlanMyDay $plan) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->plan->restore($context, [
            'task_id' => (string) $payload['task_id'],
            'date' => (string) $payload['date'],
            'position' => (string) $payload['position'],
        ]);
    }
}
