<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.1 (Figma 136:17418 dev note 4): "Archive" in the project's sidebar menu is undoable — the same
 * change as the settings' archive (project admins, audited), with an UndoToken that restores it.
 */
final class ArchiveProject
{
    public function __construct(
        private readonly UpdateProject $update,
        private readonly UndoTokens $undo,
    ) {}

    /** @return array{project: Project, undo: IssuedUndo} */
    public function handle(WorkspaceContext $context, string $projectId): array
    {
        $current = Project::query()->whereKey($projectId)->value('version');
        $project = $this->update->handle($context, $projectId, is_numeric($current) ? (int) $current : 0, ['archived' => true]);

        return ['project' => $project, 'undo' => $this->undo->issue(UnarchiveProject::class, ['id' => $project->id])];
    }
}
