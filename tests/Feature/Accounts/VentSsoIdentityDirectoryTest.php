<?php

declare(strict_types=1);

use App\Modules\Accounts\Infrastructure\SsoOrganizations;
use App\Modules\Accounts\Infrastructure\VentSsoIdentityDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * ventSSO v1.11 (docs/integration/organizations.md, admin-api.md): organisations and members
 * through the Admin API with a reason on every write; a person's organisations from the sign-in's
 * `organizations` claim; ventTask's own invitations carry the role; a guest is a ventSSO member.
 */
beforeEach(function () {
    config(['venttask.live_flags.ventsso' => true, 'venttask.ventsso.base_url' => 'https://sso.test', 'venttask.ventsso.admin_client_id' => 'admin-key', 'venttask.ventsso.admin_client_secret' => 'not-a-secret']);
    cache()->forget('ventsso-admin-token');
    $this->sub = '4242';
    Tenancy::profile($this->sub);
    Http::fake([
        'sso.test/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 900]),
        'sso.test/api/admin/v1/organizations' => Http::response(['data' => ['id' => '77', 'name' => 'Acme', 'slug' => 'acme']], 201),
        'sso.test/api/admin/v1/organizations/77/members' => Http::response(['data' => ['id' => '77']], 200),
        'sso.test/api/admin/v1/organizations/77/members/*' => Http::response(['data' => ['id' => '77']], 200),
        'sso.test/api/admin/v1/organizations/77' => Http::response(['data' => ['id' => '77', 'name' => 'Acme', 'members' => []]]),
    ]);
    $this->directory = app(VentSsoIdentityDirectory::class);
});

it('creates the organisation and makes the creator its owner, each write with a reason', function () {
    expect($this->directory->createOrganization($this->sub, 'Acme', 'hu', 'key-1'))->toBe('77')
        ->and($this->directory->membershipsFor($this->sub))->toBe([['org_id' => '77', 'name' => 'Acme', 'role' => 'owner']]);

    Http::assertSent(fn (Request $r) => $r->url() === 'https://sso.test/oauth/token' && $r['scope'] === 'admin:orgs:read admin:orgs:write' && $r['resource'] === 'https://sso.test/api/admin/v1');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://sso.test/api/admin/v1/organizations' && $r['name'] === 'Acme' && strlen($r['reason']) >= 3 && $r->header('Idempotency-Key') === ['key-1']);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://sso.test/api/admin/v1/organizations/77/members' && $r['user_id'] === 4242 && $r['role'] === 'owner' && $r->hasHeader('Authorization', 'Bearer tok'));
});

it('takes a guest invitation: a member in ventSSO, a guest here', function () {
    $invitation = $this->directory->invite('77', 'kata@example.test', 'guest', 'hu', '1');
    expect($invitation)->toStartWith('vt.guest.');

    $this->directory->acceptInvitation('77', $invitation, $this->sub);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/organizations/77/members') && $r['role'] === 'member');
    expect($this->directory->membershipsFor($this->sub))->toBe([['org_id' => '77', 'name' => 'Acme', 'role' => 'guest']]);

    // Made a member: no longer a guest.
    $this->directory->changeRole('77', $this->sub, 'member');
    expect($this->directory->membershipsFor($this->sub)[0]['role'])->toBe('member');
});

it('removes a member, and refuses an invitation id it did not make', function () {
    $this->directory->acceptInvitation('77', $this->directory->invite('77', 'a@example.test', 'member', 'en', '1'), $this->sub);
    $this->directory->removeMember('77', $this->sub);

    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/organizations/77/members/4242'));
    expect($this->directory->membershipsFor($this->sub))->toBe([])
        ->and(fn () => $this->directory->acceptInvitation('77', 'forged', $this->sub))->toThrow(InvalidArgumentException::class);
});

it('keeps the organisations of the sign-in claim, with the highest role of each', function () {
    app(SsoOrganizations::class)->remember($this->sub, [
        ['id' => 7, 'slug' => 'acme', 'name' => 'Acme', 'roles' => ['member', 'admin']],
        ['id' => '8', 'name' => 'Beta', 'roles' => ['member']],
        ['id' => '9', 'name' => 'No role here', 'roles' => []],
    ]);

    expect($this->directory->membershipsFor($this->sub))->toBe([
        ['org_id' => '7', 'name' => 'Acme', 'role' => 'admin'],
        ['org_id' => '8', 'name' => 'Beta', 'role' => 'member'],
    ]);
});
