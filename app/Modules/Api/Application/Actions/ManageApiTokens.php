<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Api\Application\Queries\ApiTokenList;
use App\Modules\Api\Domain\ApiNotEntitled;
use App\Modules\Api\Domain\ApiTokenFormat;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * M7.6 (ADR-0020, Figma 167:26622): personal API keys.
 *
 * - issue: a member (owner, admin, member — never a guest: 404) makes a key for themselves in this
 *   workspace — nobody makes one in another's name. The secret is returned here once and nowhere else
 *   (never logged, audited or kept: the row holds its SHA-256 and prefix).
 * - revoke: the key's owner, or an owner / admin for anyone's; a member never sees another's key (404).
 *   It answers 401 at once; an Undo (rule 4) brings it back while the toast stands.
 * - revokeAllOf / revokeWorkspace: the system's revocation when someone leaves, is removed, becomes a
 *   guest, or the workspace is deleted (revoked_by = "system").
 */
final class ManageApiTokens
{
    public const SYSTEM = 'system';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undos,
        private readonly Billing $billing,
        private readonly ApiTokenList $list,
        private readonly WorkspaceScope $scope,
    ) {}

    /**
     * @param  'read'|'write'  $scope
     * @return array{data: array<string, mixed>, token: string}
     */
    public function issue(WorkspaceContext $context, string $name, string $scope, ?DateTimeInterface $expiresAt): array
    {
        self::requireMember($context);
        if (! self::entitled($this->billing, (string) $context->workspaceId)) {
            throw new ApiNotEntitled;
        }
        // TODO ventSSO (ADR-0020): key issuance moves to ventSSO-issued tokens when that path exists (ADR-0020 backlog).
        $token = ApiTokenFormat::generate();
        $id = (string) Str::ulid();
        $now = now();
        $limit = $now->copy()->addDays((int) config('venttask.api.max_days'));
        $expires = $expiresAt === null ? $now->copy()->addDays((int) config('venttask.api.default_days')) : $now->copy()->setTimestamp(min($expiresAt->getTimestamp(), $limit->getTimestamp()));
        $this->db->table('api_tokens')->insert([
            'id' => $id,
            'workspace_id' => $context->workspaceId,
            'owner_sub' => $context->sub,
            'name' => trim($name),
            'prefix' => ApiTokenFormat::prefix($token),
            'token_hash' => ApiTokenFormat::hash($token),
            'scopes' => json_encode($scope === 'write' ? ['read', 'write'] : ['read'], JSON_THROW_ON_ERROR),
            'expires_at' => $expires,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record('api_token.created', $context->workspaceId, 'api_token', $id, null, [
            'prefix' => ApiTokenFormat::prefix($token), 'scope' => $scope, 'expires_at' => $expires->format(DATE_ATOM),
        ], $context->sub);

        return ['data' => (array) $this->list->one($context, $id), 'token' => $token];
    }

    /** @return array{data: array<string, mixed>, undo: IssuedUndo} */
    public function revoke(WorkspaceContext $context, string $id): array
    {
        self::requireMember($context);
        $row = $this->db->table('api_tokens')->where('id', $id)->lockForUpdate()->first();
        if ($row === null || (! ApiTokenList::seesAll($context) && $row->owner_sub !== $context->sub)) {
            throw new ResourceNotFound;
        }
        if ($row->revoked_at !== null || now()->greaterThanOrEqualTo($row->expires_at)) {
            throw new ResourceNotFound; // nothing live to revoke
        }
        $this->db->table('api_tokens')->where('id', $id)->update(['revoked_at' => now(), 'revoked_by' => $context->sub, 'updated_at' => now()]);
        $this->audit->record('api_token.revoked', $context->workspaceId, 'api_token', $id, null, ['owner' => $row->owner_sub, 'prefix' => $row->prefix], $context->sub);
        $undo = $this->undos->issue(RestoreApiToken::class, ['id' => $id, 'revoked_by' => $context->sub]);

        return ['data' => (array) $this->list->one($context, $id), 'undo' => $undo];
    }

    /** Every live key of $sub in the workspace, revoked by the system (they left, were removed, became a guest). */
    public function revokeAllOf(string $workspaceId, string $sub, string $reason): int
    {
        $system = WorkspaceContext::scoped(self::SYSTEM, $workspaceId, 'owner');

        return $this->scope->run($system, fn (): int => $this->revokeWhere($workspaceId, $sub, $reason));
    }

    /** Every live key of the workspace (it is being deleted); runs in the deletion's own scope and transaction. */
    public function revokeWorkspace(string $workspaceId): int
    {
        return $this->revokeWhere($workspaceId, null, 'workspace_deleted');
    }

    public static function entitled(Billing $billing, string $workspaceId): bool
    {
        // Fails open (owner decision 2026-12-01): a plan that does not name the key keeps the API on.
        return ($billing->entitlementsFor($workspaceId)->values['api.enabled'] ?? true) !== false;
    }

    private function revokeWhere(string $workspaceId, ?string $sub, string $reason): int
    {
        $query = $this->db->table('api_tokens')->where('workspace_id', $workspaceId)->whereNull('revoked_at');
        if ($sub !== null) {
            $query->where('owner_sub', $sub);
        }
        $rows = $query->lockForUpdate()->get(['id', 'owner_sub', 'prefix'])->all();
        foreach ($rows as $row) {
            $this->db->table('api_tokens')->where('id', $row->id)->update(['revoked_at' => now(), 'revoked_by' => self::SYSTEM, 'updated_at' => now()]);
            $this->audit->record('api_token.revoked', $workspaceId, 'api_token', trim((string) $row->id), null, ['owner' => $row->owner_sub, 'prefix' => $row->prefix, 'reason' => $reason], self::SYSTEM);
        }

        return count($rows);
    }

    private static function requireMember(WorkspaceContext $context): void
    {
        // A guest has no settings and no keys (ADR-0020): the page and every call are 404 for them.
        if (! in_array($context->role, ['owner', 'admin', 'member'], true)) {
            throw new ResourceNotFound;
        }
    }
}
