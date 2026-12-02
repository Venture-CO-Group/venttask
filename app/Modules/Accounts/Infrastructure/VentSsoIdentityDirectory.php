<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\IdentityUnavailable;
use App\Modules\Accounts\Domain\ProfileFieldReadOnly;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * ventSSO organisations (spec 3.2, 5.4–5.5), against ventSSO v1.11 (docs/integration/organizations.md,
 * admin-api.md): organisations and their members through the Admin API (an M2M key with
 * admin:orgs:read / admin:orgs:write; every write carries a reason); a person's organisations from
 * the `organizations` claim of their sign-in, kept current by webhooks (SsoOrganizations).
 *
 * ventSSO has no organisation invitations and no guest role: ventTask sends its own invitations
 * (the invited role travels in the invitation id), and a guest is a member in ventSSO, marked here.
 * Bound only with VENTSSO_ORG_API_LIVE=true.
 */
final class VentSsoIdentityDirectory implements IdentityDirectory
{
    private const ROLES = ['owner', 'admin', 'member', 'guest'];

    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
        private readonly SsoOrganizations $organizations,
    ) {}

    public function membershipsFor(string $sub): array
    {
        return $this->organizations->of($sub);
    }

    public function createOrganization(string $ownerSub, string $name, string $locale, ?string $idempotencyKey = null): string
    {
        $client = $this->admin();
        $created = ($idempotencyKey === null ? $client : $client->withHeaders(['Idempotency-Key' => $idempotencyKey]))
            ->post('/organizations', ['name' => $name, 'reason' => 'ventTask: a new workspace'])->throw()->json();
        $orgId = (string) ($created['data']['id'] ?? $created['id'] ?? '');
        if ($orgId === '') {
            throw new RuntimeException('ventSSO created an organisation without an id.');
        }
        $this->addMember($orgId, $ownerSub, 'owner', $idempotencyKey === null ? null : $idempotencyKey.':owner');
        $this->organizations->apply($ownerSub, $orgId, 'owner', $name);

        return $orgId;
    }

    /** ventSSO has no organisation invitations: ventTask's own invitation carries the role in its id. */
    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string
    {
        if (! in_array($role, self::ROLES, true) || $role === 'owner') {
            throw new InvalidArgumentException("Cannot invite as {$role}.");
        }

        return 'vt.'.$role.'.'.Str::ulid();
    }

    public function revokeInvitation(string $orgId, string $invitationId): void
    {
        // Nothing in ventSSO to revoke: the invitation was ventTask's own.
    }

    public function acceptInvitation(string $orgId, string $invitationId, string $sub): void
    {
        if (preg_match('/^vt\.(admin|member|guest)\.[0-9A-HJKMNP-TV-Z]{26}$/', $invitationId, $m) !== 1) {
            throw new InvalidArgumentException('Not a ventTask invitation id.');
        }
        $this->addMember($orgId, $sub, $m[1], $invitationId);
        $this->organizations->markGuest($orgId, $sub, $m[1] === 'guest');
        $this->organizations->apply($sub, $orgId, $m[1] === 'guest' ? 'member' : $m[1], $this->name($orgId));
    }

    public function changeRole(string $orgId, string $sub, string $role): void
    {
        if (! in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException("Unknown role {$role}.");
        }
        $ssoRole = $role === 'guest' ? 'member' : $role;
        $this->admin()->patch('/organizations/'.rawurlencode($orgId).'/members/'.self::userId($sub), ['role' => $ssoRole, 'reason' => 'ventTask: role changed by a workspace manager'])->throw();
        $this->organizations->markGuest($orgId, $sub, $role === 'guest');
        $this->organizations->apply($sub, $orgId, $ssoRole, $this->name($orgId));
    }

    public function removeMember(string $orgId, string $sub): void
    {
        $response = $this->admin()->delete('/organizations/'.rawurlencode($orgId).'/members/'.self::userId($sub), ['reason' => 'ventTask: removed from the workspace']);
        if ($response->status() !== 404) {
            $response->throw();
        }
        $this->organizations->markGuest($orgId, $sub, false);
        $this->organizations->apply($sub, $orgId, null);
    }

    private function addMember(string $orgId, string $sub, string $role, ?string $idempotencyKey): void
    {
        $client = $this->admin();
        $response = ($idempotencyKey === null ? $client : $client->withHeaders(['Idempotency-Key' => $idempotencyKey]))
            ->post('/organizations/'.rawurlencode($orgId).'/members', ['user_id' => self::userId($sub), 'role' => $role === 'guest' ? 'member' : $role, 'reason' => 'ventTask: joined the workspace']);
        if ($response->status() !== 409) { // already a member: nothing to add
            $response->throw();
        }
    }

    /**
     * ventSSO v1.11's Admin API writes a user's `name` and `locale` only (PATCH /users/{id}, scope
     * admin:users:write — not on ventTask's key yet, HUMAN-QUEUE H42). Display name, photo, time
     * zone, job title and department have no write path there: read-only here, edited in ventSSO.
     */
    private const SSO_WRITABLE = ['name', 'locale'];

    public function writableProfileFields(): array
    {
        return config('venttask.live_flags.ventsso_profile') ? self::SSO_WRITABLE : [];
    }

    public function updateProfile(string $sub, array $fields, string $idempotencyKey): void
    {
        $refused = array_values(array_diff(array_keys($fields), $this->writableProfileFields()));
        if ($refused !== []) {
            throw new ProfileFieldReadOnly($refused);
        }
        try {
            $this->admin('admin:users:write')->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->patch('/users/'.self::userId($sub), [...$fields, 'reason' => 'ventTask: the person edited their own profile'])->throw();
        } catch (Throwable $e) {
            throw new IdentityUnavailable($e);
        }
    }

    /**
     * M6.13 (H42): the Admin API's user. Owner decision 2026-12-02: with the narrow profile key
     * (scope admin:users:profile:write — ventSSO v1.12 lets it GET /users/{id} for users of
     * ventTask's app: the six profile fields, id, version), never a global admin:users:read.
     * Anyone else is 404 there: not our user, skipped silently.
     */
    public function userProfile(string $sub): ?array
    {
        try {
            $response = $this->admin('admin:users:profile:write')->get('/users/'.self::userId($sub));
        } catch (InvalidArgumentException) {
            return null; // not a ventSSO id
        } catch (Throwable $e) {
            throw new IdentityUnavailable($e);
        }
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new IdentityUnavailable;
        }
        $user = $response->json('data');

        return is_array($user) ? $user : null;
    }

    private function name(string $orgId): string
    {
        return (string) $this->admin()->get('/organizations/'.rawurlencode($orgId))->throw()->json('data.name', '');
    }

    /** ventSSO's user ids are integers; a ventTask sub is that id as a string. */
    private static function userId(string $sub): int
    {
        if (preg_match('/^[1-9][0-9]{0,17}$/', $sub) !== 1) {
            throw new InvalidArgumentException('Not a ventSSO user id.');
        }

        return (int) $sub;
    }

    private function admin(string $scope = 'admin:orgs:read admin:orgs:write'): PendingRequest
    {
        if (! config('venttask.live_flags.ventsso')) {
            throw new RuntimeException('ventSSO org API called while VENTSSO_ORG_API_LIVE=false.');
        }
        $base = rtrim((string) config('venttask.ventsso.base_url'), '/');
        $token = $this->cache->remember($scope === 'admin:orgs:read admin:orgs:write' ? 'ventsso-admin-token' : 'ventsso-admin-token:'.$scope, 600, fn (): string => (string) $this->http->asForm()->timeout(5)->post($base.'/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => config('venttask.ventsso.admin_client_id'),
            'client_secret' => config('venttask.ventsso.admin_client_secret'),
            'scope' => $scope,
            'resource' => $base.'/api/admin/v1',
        ])->throw()->json('access_token'));

        return $this->http->baseUrl($base.'/api/admin/v1')->withToken($token)->acceptJson()->timeout(8);
    }
}
