<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Files\Domain\CloudDrive\CloudDriveItem;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * M6.8 G1 (spec 23.8, Figma 146:24601 dev note 2): Google Drive files and folders linked to a task.
 *
 * The browser sends only the ids the member picked; what is stored comes from Google's API with the
 * member's own drive.file token (so only what they picked and may see): name, type, mimeType, an icon
 * URL from Google's icon host, and the webViewLink — kept only when it opens on drive.google.com or
 * docs.google.com over https. Content is never downloaded or proxied (rule 9 is for our own files):
 * whoever opens the link does so with their own Google permissions.
 *
 * Like attaching a file: commenters and up link (spec 5.2), the one who linked or an editor removes
 * (with an Undo, rule 4). A task the person cannot see is 404 (rule 2). With Drive turned off or not set
 * up, nothing new is linked, but the links stay (plain links) and can still be removed.
 */
final class DriveLinks
{
    /** Where a Drive item may open, and where its icon may come from. */
    public const LINK_HOSTS = ['drive.google.com', 'docs.google.com'];

    public const ICON_HOSTS = ['drive-thirdparty.googleusercontent.com'];

    private const ID = '/^[A-Za-z0-9_-]{10,128}$/';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly CloudDriveLinker $linker,
        private readonly CloudDriveConnections $connections,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly ActivityLog $activities,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * Links the picked items (all or nothing). An item already linked to the task is kept as it is.
     *
     * @param  array<string, mixed>  $input  ids: list<string>
     * @return list<string> the ids of the task's links for these items
     */
    public function link(WorkspaceContext $context, string $taskId, array $input): array
    {
        if (! $this->roleOn($context, $taskId)->canComment()) {
            throw new Forbidden;
        }
        $max = (int) config('venttask.google_drive.max_items');
        $valid = Validator::make($input, [
            'ids' => ['required', 'array', 'min:1', 'max:'.$max],
            'ids.*' => ['required', 'string', 'regex:'.self::ID],
        ])->validate();
        $ids = array_values(array_unique(array_map('strval', (array) $valid['ids'])));

        // Drive on here, a live connection, an allowed domain, a token Google still honours.
        $access = $this->connections->access($context);
        $items = [];
        foreach ($ids as $id) {
            $item = $this->linker->item($access, $id);
            if ($item === null || $item->id !== $id) {
                throw CloudDriveRefused::item();
            }
            $items[] = self::safe($item);
        }

        return $this->db->transaction(function () use ($context, $taskId, $items): array {
            $this->roleOn($context, $taskId); // still visible inside the transaction
            $provider = $this->linker->provider();
            $out = [];
            foreach ($items as $item) {
                $existing = $this->db->table('drive_links')->where('task_id', $taskId)->where('provider', $provider)->where('drive_id', $item->id)->whereNull('deleted_at')->value('id');
                if ($existing !== null) {
                    $out[] = (string) $existing;

                    continue;
                }
                $id = (string) Str::ulid();
                $this->db->table('drive_links')->insert([
                    'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'provider' => $provider,
                    'drive_id' => $item->id, 'kind' => $item->kind, 'name' => mb_substr($item->name, 0, 255), 'mime' => mb_substr($item->mime, 0, 255),
                    'icon' => $item->icon, 'web_view_link' => $item->webViewLink, 'linked_by' => $context->sub,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit->record('drive_link.created', $context->workspaceId, 'drive_link', $id, null, ['kind' => $item->kind], $context->sub);
                $this->activities->record($context, $taskId, 'file_attached', null, ['file' => mb_substr($item->name, 0, 255)]);
                $this->outbox->record(new FileChanged('drive_linked', (string) $context->workspaceId, $taskId, $id, $context->sub));
                $out[] = $id;
            }

            return $out;
        });
    }

    public function remove(WorkspaceContext $context, string $linkId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $linkId): IssuedUndo {
            $link = $this->db->table('drive_links')->where('id', $linkId)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($link === null) {
                throw new ResourceNotFound;
            }
            $role = $this->roleOn($context, (string) $link->task_id);
            if ($link->linked_by !== $context->sub && ! $role->canEditTasks()) {
                throw new Forbidden;
            }
            $this->db->table('drive_links')->where('id', $linkId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('drive_link.removed', $context->workspaceId, 'drive_link', $linkId, null, null, $context->sub);
            $this->activities->record($context, (string) $link->task_id, 'file_removed', ['file' => (string) $link->name], null);
            $this->outbox->record(new FileChanged('drive_removed', (string) $context->workspaceId, (string) $link->task_id, $linkId, $context->sub));

            return $this->undo->issue(RestoreDriveLink::class, ['link_id' => $linkId]);
        });
    }

    public function restore(WorkspaceContext $context, string $linkId): void
    {
        $this->db->transaction(function () use ($context, $linkId): void {
            $link = $this->db->table('drive_links')->where('id', $linkId)->whereNotNull('deleted_at')->lockForUpdate()->first();
            if ($link === null) {
                return;
            }
            $this->roleOn($context, (string) $link->task_id);
            $twin = $this->db->table('drive_links')->where('task_id', $link->task_id)->where('provider', $link->provider)->where('drive_id', $link->drive_id)->whereNull('deleted_at')->exists();
            if ($twin) {
                return; // linked again meanwhile: one live link per item
            }
            $this->db->table('drive_links')->where('id', $linkId)->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            $this->audit->record('drive_link.restored', $context->workspaceId, 'drive_link', $linkId, null, null, $context->sub);
            $this->activities->record($context, (string) $link->task_id, 'file_attached', null, ['file' => (string) $link->name]);
            $this->outbox->record(new FileChanged('drive_restored', (string) $context->workspaceId, (string) $link->task_id, $linkId, $context->sub));
        });
    }

    /** Only an https link on Drive's own hosts; an icon only from Google's icon host. Otherwise refused. */
    public static function safe(CloudDriveItem $item): CloudDriveItem
    {
        if (! in_array($item->kind, ['file', 'folder'], true) || ! self::onHost($item->webViewLink, self::LINK_HOSTS) || trim($item->name) === '') {
            throw CloudDriveRefused::item();
        }
        $icon = $item->icon !== null && self::onHost($item->icon, self::ICON_HOSTS) ? $item->icon : null;

        return new CloudDriveItem($item->id, $item->kind, trim($item->name), $item->mime, $icon !== null && strlen($icon) <= 512 ? $icon : null, $item->webViewLink);
    }

    /** @param  list<string>  $hosts */
    public static function onHost(string $url, array $hosts): bool
    {
        if (strlen($url) > 2048 || preg_match('/[\s\\\\<>"\']/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && in_array(strtolower((string) ($parts['host'] ?? '')), $hosts, true)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']);
    }

    private function roleOn(WorkspaceContext $context, string $taskId): ProjectRole
    {
        return $this->tasks->roleForId($context, $taskId) ?? throw new ResourceNotFound;
    }
}
