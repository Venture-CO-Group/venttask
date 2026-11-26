<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Infrastructure\FakeIdentityDirectory;
use App\Modules\Accounts\Infrastructure\VentSsoIdentityDirectory;
use Illuminate\Support\Facades\Http;

it('binds the Fake directory while VENTSSO_ORG_API_LIVE=false', function () {
    expect(app(IdentityDirectory::class))->toBeInstanceOf(FakeIdentityDirectory::class);
});

it('never calls ventSSO while the live flag is off', function () {
    Http::fake();

    expect(fn () => app(VentSsoIdentityDirectory::class)->membershipsFor('sub-1'))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('reads memberships from the org API with a client-credentials token when live', function () {
    config(['venttask.live_flags.ventsso' => true, 'venttask.ventsso.base_url' => 'https://sso.example.test']);
    Http::fake([
        'sso.example.test/oauth/token' => Http::response(['access_token' => 'm2m-token']),
        'sso.example.test/api/v1/users/*' => Http::response(['data' => [['org_id' => 'org-1', 'name' => 'Alpha', 'role' => 'admin']]]),
    ]);

    expect(app(VentSsoIdentityDirectory::class)->membershipsFor('sub 1'))
        ->toBe([['org_id' => 'org-1', 'name' => 'Alpha', 'role' => 'admin']]);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/users/sub%201/organizations')
        && $request->hasHeader('Authorization', 'Bearer m2m-token'));
});

it('keeps Fake directory state across instances through the cache store', function () {
    $store = cache()->store();
    $orgId = (new FakeIdentityDirectory($store))->createOrganization('sub-1', 'Alpha', 'en');

    expect((new FakeIdentityDirectory($store))->membershipsFor('sub-1'))
        ->toBe([['org_id' => $orgId, 'name' => 'Alpha', 'role' => 'owner']]);
});
