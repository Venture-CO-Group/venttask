<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of archiving from the sidebar: active again (project admins — checked again now). */
final class UnarchiveProject implements Undoable
{
    public function __construct(private readonly UpdateProject $update) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $id = (string) $payload['id'];
        $version = Project::query()->whereKey($id)->value('version');
        $this->update->handle($context, $id, is_numeric($version) ? (int) $version : 0, ['archived' => false]);
    }
}
