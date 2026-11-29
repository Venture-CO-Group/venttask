<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a folder: the same id, name and place, and its projects back in it (rule 4). */
final class RestoreFolder implements Undoable
{
    public function __construct(private readonly ManageFolders $folders) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->folders->restore($context, [
            'id' => (string) $payload['id'],
            'name' => (string) $payload['name'],
            'position' => (int) $payload['position'],
            'created_by' => (string) $payload['created_by'],
            'projects' => array_values(array_map('strval', (array) $payload['projects'])),
        ]);
    }
}
