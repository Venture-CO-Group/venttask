<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.8 G1 (and M6.9): a workspace's integration switches, read in the current scope (RLS: only a
 * workspace the person belongs to answers; any other reads as "off"). No row = off, no domain limit.
 */
final class WorkspaceIntegrations
{
    /** The switches owners and admins set: Google Drive (M6.8 G1) and the Claude AI assistant (M6.9). */
    public const KINDS = ['google_drive', 'ai'];

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{enabled: bool, allowed_domains: list<string>} */
    public function of(string $workspaceId, string $kind): array
    {
        $row = $this->db->table('workspace_integrations')->where('workspace_id', $workspaceId)->where('kind', $kind)->first(['enabled', 'allowed_domains']);

        return [
            'enabled' => $row !== null && (bool) $row->enabled,
            'allowed_domains' => $row === null ? [] : array_values(array_filter((array) json_decode((string) $row->allowed_domains, true), 'is_string')),
        ];
    }

    /**
     * M6.10 (Figma 161:26595 / 161:26638 / 161:26695): Google's card state — off; pending (turned on
     * for a Google Workspace domain whose admin has not let the ventTask app in yet, see
     * CheckGoogleAccess); on — with when it was asked for and who turned it on.
     *
     * @return array{status: 'off'|'pending'|'on', requested_at: string|null, enabled_by: string|null}
     */
    public function googleState(string $workspaceId): array
    {
        $row = $this->db->table('workspace_integrations')->where('workspace_id', $workspaceId)->where('kind', 'google_drive')->first(['enabled', 'settings', 'updated_by']);
        $settings = $row === null ? [] : (array) json_decode((string) $row->settings, true);
        $status = $row === null || ! (bool) $row->enabled ? 'off' : (isset($settings['requested_at']) && ! isset($settings['verified_at']) ? 'pending' : 'on');

        return [
            'status' => $status,
            'requested_at' => is_string($settings['requested_at'] ?? null) ? $settings['requested_at'] : null,
            'enabled_by' => $status === 'off' ? null : (is_string($settings['enabled_by'] ?? null) ? $settings['enabled_by'] : ($row?->updated_by === null ? null : (string) $row->updated_by)),
        ];
    }

    /**
     * Whether an account of this Google Workspace domain (the ID token's hd; null = a consumer account)
     * may be used here: any account when the list is empty, otherwise only one of the listed domains.
     *
     * @param  list<string>  $allowed
     */
    public static function domainAllowed(array $allowed, ?string $domain): bool
    {
        return $allowed === [] || ($domain !== null && in_array(strtolower($domain), $allowed, true));
    }
}
