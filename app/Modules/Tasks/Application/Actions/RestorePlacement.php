<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of "remove from project": the task returns to the same section and position (rule 4). */
final class RestorePlacement implements Undoable
{
    public function __construct(private readonly PlaceTask $place) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->place->restorePlacement($context, [
            'task_id' => (string) $payload['task_id'],
            'project_id' => (string) $payload['project_id'],
            'section_id' => isset($payload['section_id']) ? (string) $payload['section_id'] : null,
            'position' => (string) $payload['position'],
        ]);
    }
}
