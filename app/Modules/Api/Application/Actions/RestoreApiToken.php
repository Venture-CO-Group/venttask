<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Api\Application\Queries\ApiTokenList;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\LiveMembership;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * The Undo of revoking a key (rule 4; Figma 167:26622 dev note 4): the same key works again. Only the
 * one who revoked it, still allowed to (their role now), while the key has not expired, was not
 * revoked again by the system since, and its owner is still a member who may hold a key.
 */
final class RestoreApiToken implements Undoable
{
    /** The toast offers Undo for 10 s (dev note 4); a few seconds more cover a slow network, no longer. */
    public const WINDOW_SECONDS = 15;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly LiveMembership $memberships,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $id = (string) ($payload['id'] ?? '');
        if (($payload['revoked_by'] ?? null) !== $context->sub || ! in_array($context->role, ['owner', 'admin', 'member'], true)) {
            throw new ResourceNotFound;
        }
        $row = $this->db->table('api_tokens')->where('id', $id)->lockForUpdate()->first();
        if ($row === null || $row->revoked_by !== $context->sub || $row->revoked_at === null || now()->greaterThanOrEqualTo($row->expires_at)
            || now()->subSeconds(self::WINDOW_SECONDS)->greaterThan($row->revoked_at)
            || (! ApiTokenList::seesAll($context) && $row->owner_sub !== $context->sub)) {
            throw new ResourceNotFound;
        }
        $owner = $this->memberships->of((string) $row->owner_sub, (string) $context->workspaceId);
        if ($owner === null || $owner['role'] === 'guest') {
            throw new ResourceNotFound;
        }
        $this->db->table('api_tokens')->where('id', $id)->update(['revoked_at' => null, 'revoked_by' => null, 'updated_at' => now()]);
        $this->audit->record('api_token.restored', $context->workspaceId, 'api_token', $id, null, ['owner' => $row->owner_sub, 'prefix' => $row->prefix], $context->sub);
    }
}
