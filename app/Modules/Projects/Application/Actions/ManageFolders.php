<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\Sidebar;
use App\Modules\Projects\Domain\Models\ProjectFolder;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * M6.1 N4 (spec 23.1): folders above projects — workspace-level, created, renamed and deleted by
 * owners and admins. A folder a member cannot see anything in does not exist for them (404, not 403:
 * its name may be about private projects). Deleting is undoable: the folder and its projects return.
 */
final class ManageFolders
{
    /**
     * /v1 takes 1–80 characters (closing review I3: never narrowed); the Figma's 60 (152:25876 dev
     * note 3) is the folder dialog's limit only (FolderDialog.vue).
     */
    public const NAME_MAX = 80;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
        private readonly Sidebar $sidebar,
    ) {}

    public function create(WorkspaceContext $context, string $name): ProjectFolder
    {
        if (! Sidebar::canManageFolders($context)) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context, $name): ProjectFolder {
            $this->ensureFree($context, $name, null);
            $position = (int) $this->db->table('project_folders')->max('position') + 1;
            $folder = ProjectFolder::query()->create([
                'workspace_id' => $context->workspaceId, 'name' => $name, 'position' => $position, 'created_by' => $context->sub,
            ]);
            $this->audit->record('folder.created', $context->workspaceId, 'folder', $folder->id, null, ['name' => $name], $context->sub);

            return $folder;
        });
    }

    public function rename(WorkspaceContext $context, string $folderId, string $name): ProjectFolder
    {
        return $this->db->transaction(function () use ($context, $folderId, $name): ProjectFolder {
            $folder = $this->find($context, $folderId);
            $this->ensureFree($context, $name, $folder->id);
            $before = ['name' => $folder->name];
            $folder->name = $name;
            $folder->save();
            $this->audit->record('folder.renamed', $context->workspaceId, 'folder', $folder->id, $before, ['name' => $name], $context->sub);

            return $folder;
        });
    }

    /** The projects leave the folder (they stay where they are otherwise); Undo brings both back. */
    public function delete(WorkspaceContext $context, string $folderId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $folderId): IssuedUndo {
            $folder = $this->find($context, $folderId);
            $projects = $this->db->table('projects')->where('folder_id', $folder->id)->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
            $snapshot = ['id' => $folder->id, 'name' => $folder->name, 'position' => $folder->position, 'created_by' => $folder->created_by, 'projects' => $projects];
            $folder->delete(); // projects.folder_id → null (FK)
            $this->audit->record('folder.deleted', $context->workspaceId, 'folder', $folder->id, ['name' => $folder->name, 'projects' => $projects], null, $context->sub);

            return $this->undo->issue(RestoreFolder::class, $snapshot);
        });
    }

    /** @param  array{id: string, name: string, position: int, created_by: string, projects: list<string>}  $snapshot */
    public function restore(WorkspaceContext $context, array $snapshot): void
    {
        if (! Sidebar::canManageFolders($context)) {
            throw new Forbidden;
        }
        $this->db->transaction(function () use ($context, $snapshot): void {
            if (ProjectFolder::query()->whereKey($snapshot['id'])->exists()) {
                return;
            }
            ProjectFolder::query()->create([
                'id' => $snapshot['id'], 'workspace_id' => $context->workspaceId, 'name' => $snapshot['name'],
                'position' => $snapshot['position'], 'created_by' => $snapshot['created_by'],
            ]);
            // Only projects nobody has put into another folder since.
            $this->db->table('projects')->whereIn('id', $snapshot['projects'])->whereNull('folder_id')->update(['folder_id' => $snapshot['id']]);
            $this->audit->record('folder.restored', $context->workspaceId, 'folder', $snapshot['id'], null, ['name' => $snapshot['name']], $context->sub);
        });
    }

    /**
     * Unique per workspace, case and surrounding spaces aside (dev note 3: "A folder with this name
     * exists"). One writer per workspace at a time, so two tabs cannot both take a name. Only owners and
     * admins get here — they manage every folder of the workspace.
     */
    private function ensureFree(WorkspaceContext $context, string $name, ?string $except): void
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:folders:{$context->workspaceId}"]);
        $taken = $this->db->table('project_folders')->where('workspace_id', $context->workspaceId)
            ->whereRaw('lower(btrim(name)) = lower(btrim(?))', [$name])
            ->when($except !== null, fn ($q) => $q->where('id', '!=', $except))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'errors.folder_name_taken']);
        }
    }

    private function find(WorkspaceContext $context, string $folderId): ProjectFolder
    {
        $folder = ProjectFolder::query()->whereKey($folderId)->lockForUpdate()->first();
        if ($folder === null || ! in_array($folder->id, $this->sidebar->visibleFolderIds($context), true)) {
            throw new ResourceNotFound;
        }
        if (! Sidebar::canManageFolders($context)) {
            throw new Forbidden;
        }

        return $folder;
    }
}
