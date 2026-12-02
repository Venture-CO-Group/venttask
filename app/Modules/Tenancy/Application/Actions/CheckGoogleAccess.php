<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Files\Application\Queries\GoogleAccess;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.10 (Figma 161:26638 + dev note 2): Google Drive turned on for a Google Workspace domain waits for
 * that domain's admin to allow the ventTask app (Admin console → Security → API controls). ventTask
 * cannot ask Google about another organisation's policy; the proof is the first member account of an
 * allowed domain that Google let link (drive.file) — then the workspace is "On". Checked every 15
 * minutes for every waiting workspace (integrations:check-google) and on "Check now" (owner / admin).
 */
final class CheckGoogleAccess
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly GoogleAccess $access,
        private readonly AuditLog $audit,
    ) {}

    /** "Check now": true when the workspace is no longer waiting. */
    public function now(WorkspaceContext $context): bool
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new Forbidden;
        }

        return $this->check($this->db, (string) $context->workspaceId, $context->sub);
    }

    /** The scheduled run over every waiting workspace (the owner connection). @return int how many were confirmed */
    public function all(ConnectionInterface $owner): int
    {
        $done = 0;
        $waiting = $owner->table('workspace_integrations')->where('kind', 'google_drive')->where('enabled', true)
            ->whereRaw("jsonb_exists(settings, 'requested_at')")->whereRaw("not jsonb_exists(settings, 'verified_at')")
            ->whereNotIn('workspace_id', $owner->table('workspaces')->whereNotNull('deleted_at')->select('id')) // M6.12
            ->pluck('workspace_id');
        foreach ($waiting as $workspaceId) {
            $done += $this->check($owner, trim((string) $workspaceId), null) ? 1 : 0;
        }

        return $done;
    }

    private function check(ConnectionInterface $db, string $workspaceId, ?string $by): bool
    {
        $row = $db->table('workspace_integrations')->where('workspace_id', $workspaceId)->where('kind', 'google_drive')->first(['enabled', 'allowed_domains', 'settings']);
        if ($row === null || ! (bool) $row->enabled) {
            return false;
        }
        $settings = (array) json_decode((string) $row->settings, true);
        if (! isset($settings['requested_at']) || isset($settings['verified_at'])) {
            return true;
        }
        $domains = array_values(array_filter((array) json_decode((string) $row->allowed_domains, true), 'is_string'));
        $members = $db->table('workspace_members')->where('workspace_id', $workspaceId)->pluck('sub')->map(fn ($s): string => (string) $s)->all();
        if (! $this->access->granted($members, $domains, $db)) {
            return false;
        }
        $db->table('workspace_integrations')->where('workspace_id', $workspaceId)->where('kind', 'google_drive')
            ->update(['settings' => json_encode([...$settings, 'verified_at' => now()->toAtomString()], JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        if ($by !== null) {
            $this->audit->record('workspace_integration.google_drive_verified', $workspaceId, 'workspace_integration', 'google_drive', null, ['domains' => $domains], $by);
        }

        return true;
    }
}
