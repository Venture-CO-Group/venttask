<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a section: the same id, name, place and done flag (rule 4). */
final class RestoreSection implements Undoable
{
    public function __construct(private readonly ManageSections $sections) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->sections->restore($context, [
            'id' => (string) $payload['id'],
            'project_id' => (string) $payload['project_id'],
            'name' => (string) $payload['name'],
            'position' => (string) $payload['position'],
            'is_done_column' => (bool) $payload['is_done_column'],
            'wip_limit' => isset($payload['wip_limit']) ? (int) $payload['wip_limit'] : null,
        ]);
    }
}
