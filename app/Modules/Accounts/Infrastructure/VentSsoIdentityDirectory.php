<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

/**
 * ventSSO organisation API (spec 3.2, 5.4–5.5). Bound only when VENTSSO_ORG_API_LIVE=true.
 *
 * TODO ventSSO (HUMAN-QUEUE H2): the endpoint shapes below are this app's expectation of the
 * org API and must be checked against the real contract before the flag is switched on.
 */
final class VentSsoIdentityDirectory implements IdentityDirectory
{
    public function __construct(private readonly Http $http) {}

    public function membershipsFor(string $sub): array
    {
        /** @var list<array{org_id: string, name: string, role: string}> $data */
        $data = $this->client()->get('/api/v1/users/'.rawurlencode($sub).'/organizations', ['app' => 'venttask'])
            ->throw()->json('data', []);

        return array_values(array_map(fn (array $m): array => [
            'org_id' => (string) $m['org_id'],
            'name' => (string) $m['name'],
            'role' => (string) $m['role'],
        ], $data));
    }

    public function createOrganization(string $ownerSub, string $name, string $locale, ?string $idempotencyKey = null): string
    {
        $client = $this->client();
        if ($idempotencyKey !== null) {
            $client = $client->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        return (string) $client->post('/api/v1/organizations', [
            'name' => $name,
            'owner_sub' => $ownerSub,
            'locale' => $locale,
            'app' => 'venttask',
        ])->throw()->json('data.org_id');
    }

    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string
    {
        return (string) $this->client()->post('/api/v1/organizations/'.rawurlencode($orgId).'/invitations', [
            'email' => $email,
            'role' => $role,
            'locale' => $locale,
            'invited_by_sub' => $invitedBySub,
        ])->throw()->json('data.id');
    }

    public function revokeInvitation(string $orgId, string $invitationId): void
    {
        $this->client()->delete('/api/v1/organizations/'.rawurlencode($orgId).'/invitations/'.rawurlencode($invitationId))->throw();
    }

    public function acceptInvitation(string $orgId, string $invitationId, string $sub): void
    {
        $this->client()->post('/api/v1/organizations/'.rawurlencode($orgId).'/invitations/'.rawurlencode($invitationId).'/accept', ['sub' => $sub])->throw();
    }

    public function changeRole(string $orgId, string $sub, string $role): void
    {
        $this->client()->patch('/api/v1/organizations/'.rawurlencode($orgId).'/members/'.rawurlencode($sub), ['role' => $role])->throw();
    }

    public function removeMember(string $orgId, string $sub): void
    {
        $this->client()->delete('/api/v1/organizations/'.rawurlencode($orgId).'/members/'.rawurlencode($sub))->throw();
    }

    private function client(): PendingRequest
    {
        if (! config('venttask.live_flags.ventsso')) {
            throw new RuntimeException('ventSSO org API called while VENTSSO_ORG_API_LIVE=false.');
        }

        $base = rtrim((string) config('venttask.ventsso.base_url'), '/');

        $token = $this->http->asForm()->timeout(5)->post($base.'/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => config('venttask.ventsso.client_id'),
            'client_secret' => config('venttask.ventsso.client_secret'),
            'scope' => 'organizations',
        ])->throw()->json('access_token');

        return $this->http->baseUrl($base)->withToken((string) $token)->acceptJson()->timeout(5)->retry(2, 200, throw: false);
    }
}
