<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Api\Domain\Events\WebhookEndpointDisabled;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceAdmins;
use Illuminate\Database\ConnectionInterface;

/**
 * ADR-0021: who an endpoint speaks for, and switching it off automatically. An endpoint sends what its
 * creator may see; it lives only while the creator is an owner or admin of the workspace. Disabling
 * is a state, never a deletion (rule 10 in spirit): an admin turns it back on. Call inside the
 * workspace's scope and a transaction.
 */
final class WebhookEndpointGuard
{
    public const ACTOR = 'system:webhooks';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly MembershipRole $roles,
        private readonly WorkspaceAdmins $admins,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    /** The creator's role while it lets them run an endpoint (owner / admin), else null. */
    public function creatorRole(object $endpoint): ?string
    {
        if (! is_string($endpoint->created_by) || $endpoint->created_by === '') {
            return null;
        }
        $role = $this->roles->of($endpoint->created_by, (string) $endpoint->workspace_id);

        return in_array($role, ['owner', 'admin'], true) ? $role : null;
    }

    /**
     * Switches the endpoint off for $reason (failing | creator_lost_access | creator_erased) unless it
     * is off already, and tells who must hear it: the creator about failures, the other admins otherwise.
     */
    public function disable(object $endpoint, string $reason, bool $forgetCreator = false): void
    {
        $workspaceId = (string) $endpoint->workspace_id;
        $changes = ['disabled_at' => now(), 'disabled_reason' => $reason, 'updated_at' => now(), 'version' => $this->db->raw('version + 1')];
        if ($forgetCreator) {
            $changes['created_by'] = null;
        }
        $switched = $this->db->table('webhook_endpoints')->where('id', $endpoint->id)->whereNull('disabled_at')->update($changes);
        if ($forgetCreator && $switched === 0) {
            $this->db->table('webhook_endpoints')->where('id', $endpoint->id)->update(['created_by' => null, 'updated_at' => now()]);
        }
        if ($switched === 0) {
            return;
        }
        $creator = is_string($endpoint->created_by) ? $endpoint->created_by : null;
        $this->audit->record('webhook.disabled', $workspaceId, 'webhook_endpoint', (string) $endpoint->id, null, ['reason' => $reason], self::ACTOR);
        $recipients = $reason === 'failing'
            ? array_values(array_filter([$creator]))
            : array_values(array_filter($this->admins->of($workspaceId), fn (string $sub): bool => $sub !== $creator));
        if ($recipients !== []) {
            $this->outbox->record(new WebhookEndpointDisabled($workspaceId, (string) $endpoint->id, $reason, self::label((string) $endpoint->url), $recipients));
        }
    }

    /** What a notification may show of a URL: its host and path, never the query (it may carry a token). */
    public static function label(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        return mb_substr($host.$path, 0, 80);
    }
}
