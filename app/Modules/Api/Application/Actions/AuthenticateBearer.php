<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Api\Domain\ApiNotEntitled;
use App\Modules\Api\Domain\ApiTokenFormat;
use App\Modules\Api\Domain\ApiTokenReadOnly;
use App\Modules\Api\Domain\ApiTokenRejected;
use App\Modules\Api\Domain\AuthenticatedKey;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\LiveMembership;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Log;

/**
 * ADR-0020: a Bearer `vtk_…` key on /api/v1/w/{slug}/… — every check, in this order:
 *
 *  1. shape and checksum, then the live key by its SHA-256 (revoked / expired / unknown → 401);
 *  2. its owner's membership of the key's workspace right now, computed on the server (rule 1): gone
 *     → 401; a guest → the keys are revoked and 401 (a guest holds no key);
 *  3. the URL's workspace must be the key's (another one → 404, never revealing the key);
 *  4. a read key only reads (403); writing needs the api.enabled entitlement (402, rule 10);
 *  5. the per-key rate limit (429);
 *  6. last use recorded at most once a minute; the first use is audited.
 *
 * The secret is never logged: only the key's id once it is known.
 */
final class AuthenticateBearer
{
    private const TOUCH_EVERY_SECONDS = 60;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly LiveMembership $memberships,
        private readonly ManageApiTokens $tokens,
        private readonly Billing $billing,
        private readonly RateLimiter $limiter,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
    ) {}

    /** Failed key attempts per client address and minute, counted before any lookup (security review S2). */
    private const FAILURES_PER_MINUTE = 30;

    public function handle(#[\SensitiveParameter] string $token, string $slug, string $method, string $ip = ''): AuthenticatedKey
    {
        $client = 'api-token-fail:'.hash('sha256', $ip.'|'.(string) config('app.key'));
        if ($this->limiter->tooManyAttempts($client, (int) config('venttask.api.failures_per_minute', self::FAILURES_PER_MINUTE))) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => $this->limiter->availableIn($client)]);
        }
        $reject = function (string $reason, ?string $id = null) use ($client): never {
            $this->limiter->hit($client, 60);
            // The reason and the key's id when known — never the key; the address only as a keyed hash.
            Log::notice('api_token_rejected', ['event' => 'api_token_rejected', 'reason' => $reason, 'api_token_id' => $id, 'client' => substr($client, 15, 16)]);

            throw new ApiTokenRejected;
        };
        if (! ApiTokenFormat::isWellFormed($token)) {
            $reject('malformed');
        }
        $row = $this->db->selectOne('select id, workspace_id, owner_sub, scopes, last_used_at from venttask_api_token_for(?, ?)', [ApiTokenFormat::hash($token), now()]);
        if ($row === null) {
            $reject('unknown_revoked_or_expired');
        }
        $id = trim((string) $row->id);
        $workspaceId = trim((string) $row->workspace_id);
        $owner = (string) $row->owner_sub;

        $membership = $this->memberships->refreshed($owner, $workspaceId);
        if ($membership === null) {
            $reject('not_a_member', $id);
        }
        if (! in_array($membership['role'], ['owner', 'admin', 'member'], true)) {
            $this->tokens->revokeAllOf($workspaceId, $owner, 'became_guest');
            $reject('guest', $id);
        }
        if ($membership['slug'] !== $slug) {
            throw new ResourceNotFound;
        }

        $scopes = json_decode((string) $row->scopes, true);
        $writes = is_array($scopes) && in_array('write', $scopes, true);
        $reading = in_array(strtoupper($method), ['GET', 'HEAD'], true);
        if (! $reading && ! $writes) {
            throw new ApiTokenReadOnly;
        }
        if (! $reading && ! ManageApiTokens::entitled($this->billing, $workspaceId)) {
            throw new ApiNotEntitled;
        }

        $this->throttle($id);
        $key = new AuthenticatedKey($id, $workspaceId, $owner, $membership['role'], $writes ? 'write' : 'read');
        $this->touch($key, $row->last_used_at === null ? null : (string) $row->last_used_at);

        return $key;
    }

    private function throttle(string $id): void
    {
        $limit = (int) config('venttask.api.requests_per_minute');
        $bucket = 'api-token:'.$id;
        if ($this->limiter->tooManyAttempts($bucket, $limit)) {
            $retry = $this->limiter->availableIn($bucket);

            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => $retry, 'X-RateLimit-Limit' => $limit, 'X-RateLimit-Remaining' => 0]);
        }
        $this->limiter->hit($bucket, 60);
    }

    /** last_used_at at most once a minute (no write per request); the very first use is audited once. */
    private function touch(AuthenticatedKey $key, ?string $lastUsedAt): void
    {
        if ($lastUsedAt !== null && now()->subSeconds(self::TOUCH_EVERY_SECONDS)->lessThan($lastUsedAt)) {
            return;
        }
        $context = WorkspaceContext::scoped($key->ownerSub, $key->workspaceId, $key->role);
        $this->scope->run($context, function () use ($key): void {
            $row = $this->db->table('api_tokens')->where('id', $key->id)->lockForUpdate()->first(['last_used_at', 'prefix']);
            if ($row === null || ($row->last_used_at !== null && now()->subSeconds(self::TOUCH_EVERY_SECONDS)->lessThan($row->last_used_at))) {
                return; // another request just did it
            }
            $this->db->table('api_tokens')->where('id', $key->id)->update(['last_used_at' => now()]);
            if ($row->last_used_at === null) {
                $this->audit->record('api_token.first_used', $key->workspaceId, 'api_token', $key->id, null, ['prefix' => $row->prefix], $key->ownerSub);
            }
        });
    }
}
