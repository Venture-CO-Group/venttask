<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Projects\Application\Queries\Templates;
use App\Modules\Projects\Domain\Models\ProjectTemplate;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.5 T6: renaming and deleting a template — the workspace's by its owners and admins, a personal
 * one by its owner. Deleting is undoable (rule 4): the row stays with deleted_at until the Undo.
 */
final class ManageTemplates
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Templates $templates,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
    ) {}

    /** @param  array{name?: string, description?: string|null}  $changes */
    public function update(WorkspaceContext $context, string $id, array $changes): ProjectTemplate
    {
        return $this->db->transaction(function () use ($context, $id, $changes): ProjectTemplate {
            $template = $this->manageable($context, $id);
            if (isset($changes['name'])) {
                $template->name = mb_substr(trim($changes['name']), 0, 120);
            }
            if (array_key_exists('description', $changes)) {
                $description = trim((string) $changes['description']);
                $template->description = $description === '' ? null : mb_substr($description, 0, 500);
            }
            $template->save();
            $this->audit->record('template.updated', $context->workspaceId, 'project_template', $template->id, null, ['name' => $template->name], $context->sub);

            return $template;
        });
    }

    public function delete(WorkspaceContext $context, string $id): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $id): IssuedUndo {
            $template = $this->manageable($context, $id);
            $template->forceFill(['deleted_at' => now(), 'deleted_by' => $context->sub])->save();
            $this->audit->record('template.deleted', $context->workspaceId, 'project_template', $template->id, ['name' => $template->name], null, $context->sub);

            return $this->undo->issue(RestoreTemplate::class, ['id' => $template->id]);
        });
    }

    public function restore(WorkspaceContext $context, string $id): void
    {
        $this->db->transaction(function () use ($context, $id): void {
            $template = $this->templates->find($context, $id, null, trashed: true);
            if (! Templates::canManage($context, $template)) {
                throw new Forbidden;
            }
            $template->forceFill(['deleted_at' => null, 'deleted_by' => null])->save();
            $this->audit->record('template.restored', $context->workspaceId, 'project_template', $template->id, null, ['name' => $template->name], $context->sub);
        });
    }

    private function manageable(WorkspaceContext $context, string $id): ProjectTemplate
    {
        $template = $this->templates->find($context, $id);
        if (! Templates::canManage($context, $template)) {
            throw new Forbidden;
        }

        return $template;
    }
}
