<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StatusHistory;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Events\ProjectStatusPosted;
use App\Modules\Projects\Domain\ProjectStatus;
use App\Modules\Projects\Domain\StatusUpdateLocked;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * M6.3 N6 (spec 23.3, Figma 140:21393 + dev notes): a status update is a status and a Tiptap text
 * (allowlist, rule: no raw HTML). Project admins post (M6.10, Figma 154:26167 dev note 2); the project's status becomes the latest
 * update's; the followers hear it (ProjectStatusPosted → Notifications). The author edits it within
 * 15 minutes; the author or a project admin deletes it, with Undo (rule 4).
 */
final class StatusUpdates
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly StatusHistory $history,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  array<mixed>  $body  Tiptap JSON
     * @return array<string, mixed> the update as the history shows it
     */
    public function post(WorkspaceContext $context, string $projectId, string $status, array $body): array
    {
        $role = $this->access->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }
        $clean = RichText::clean($body, null, true, $context->workspaceId);

        return $this->db->transaction(function () use ($context, $projectId, $status, $clean): array {
            $id = (string) Str::ulid();
            $this->db->table('project_status_updates')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'status' => $status,
                'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'author_sub' => $context->sub,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->db->table('projects')->where('id', $projectId)->update(['status' => $status, 'updated_at' => now()]);
            $this->audit->record('project.status_posted', $context->workspaceId, 'project', $projectId, null, ['update_id' => $id, 'status' => $status], $context->sub);
            $this->outbox->record(new ProjectChanged('status', (string) $context->workspaceId, $projectId, (string) $context->sub));
            $this->outbox->record(new ProjectStatusPosted((string) $context->workspaceId, $projectId, $id, (string) $context->sub));

            return $this->history->one($id) ?? throw new ResourceNotFound;
        });
    }

    /**
     * @param  array{status?: string, body?: array<mixed>}  $changes
     * @return array<string, mixed>
     */
    public function edit(WorkspaceContext $context, string $updateId, array $changes): array
    {
        return $this->db->transaction(function () use ($context, $updateId, $changes): array {
            $row = $this->visible($context, $updateId, lock: true);
            if ($row->author_sub !== $context->sub || $this->access->roleFor($context, (string) $row->project_id)?->canManage() !== true) {
                throw new Forbidden;
            }
            if (now()->greaterThan(Carbon::parse((string) $row->created_at)->addMinutes(ProjectStatus::EDIT_MINUTES))) {
                throw new StatusUpdateLocked;
            }
            $set = ['edited_at' => now(), 'updated_at' => now()];
            if (isset($changes['status'])) {
                $set['status'] = $changes['status'];
            }
            if (isset($changes['body'])) {
                $set['body'] = json_encode(RichText::clean($changes['body'], null, true, $context->workspaceId)->document, JSON_THROW_ON_ERROR);
            }
            $this->db->table('project_status_updates')->where('id', $updateId)->update($set);
            $this->settle($context, (string) $row->project_id);
            $this->audit->record('project.status_edited', $context->workspaceId, 'project', (string) $row->project_id, ['status' => $row->status], ['update_id' => $updateId, 'status' => $set['status'] ?? $row->status], $context->sub);

            return $this->history->one($updateId) ?? throw new ResourceNotFound;
        });
    }

    public function delete(WorkspaceContext $context, string $updateId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $updateId): IssuedUndo {
            $row = $this->visible($context, $updateId, lock: true);
            $role = $this->access->roleFor($context, (string) $row->project_id);
            $mine = $row->author_sub === $context->sub && $role?->canManage() === true;
            if (! $mine && $role?->canManage() !== true) {
                throw new Forbidden;
            }
            $this->db->table('project_status_updates')->where('id', $updateId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->settle($context, (string) $row->project_id);
            $this->audit->record('project.status_deleted', $context->workspaceId, 'project', (string) $row->project_id, ['update_id' => $updateId], null, $context->sub);

            return $this->undo->issue(RestoreStatusUpdate::class, ['id' => $updateId, 'project_id' => (string) $row->project_id]);
        });
    }

    /** The Undo of a delete: the same update back in the history, and the status it gives. */
    public function restore(WorkspaceContext $context, string $updateId, string $projectId): void
    {
        $this->db->transaction(function () use ($context, $updateId, $projectId): void {
            $role = $this->access->roleFor($context, $projectId);
            if ($role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canManage()) {
                throw new Forbidden;
            }
            $this->db->table('project_status_updates')->where('id', $updateId)->where('project_id', $projectId)->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            $this->settle($context, $projectId);
            $this->audit->record('project.status_restored', $context->workspaceId, 'project', $projectId, null, ['update_id' => $updateId], $context->sub);
        });
    }

    /** The project's status is its latest live update's (none left: no status). */
    private function settle(WorkspaceContext $context, string $projectId): void
    {
        $latest = $this->db->table('project_status_updates')->where('project_id', $projectId)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->value('status');
        $this->db->table('projects')->where('id', $projectId)->update(['status' => is_string($latest) ? $latest : null, 'updated_at' => now()]);
        $this->outbox->record(new ProjectChanged('status', (string) $context->workspaceId, $projectId, (string) $context->sub));
    }

    /** A live update of a project the person sees — anything else does not exist for them (404). */
    private function visible(WorkspaceContext $context, string $updateId, bool $lock = false): object
    {
        $query = $this->db->table('project_status_updates')->where('id', $updateId)->whereNull('deleted_at');
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'project_id', 'status', 'author_sub', 'created_at']);
        if ($row === null || $this->access->roleFor($context, (string) $row->project_id) === null) {
            throw new ResourceNotFound;
        }

        return $row;
    }
}
