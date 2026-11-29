<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Infrastructure\FakeIdentityDirectory;
use App\Modules\Accounts\Infrastructure\SsoOrganizations;
use App\Modules\Accounts\Infrastructure\VentSsoIdentityDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\Support\Tenancy;

it('binds the Fake directory while VENTSSO_ORG_API_LIVE=false', function () {
    expect(app(IdentityDirectory::class))->toBeInstanceOf(FakeIdentityDirectory::class);
});

it('never calls ventSSO while the live flag is off', function () {
    Http::fake();

    expect(fn () => app(VentSsoIdentityDirectory::class)->createOrganization('1', 'Alpha', 'en'))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('reads a person\'s organisations from their sign-in, not from a lookup ventSSO v1.11 does not have', function () {
    config(['venttask.live_flags.ventsso' => true]);
    Http::fake();
    Tenancy::profile('101');
    app(SsoOrganizations::class)->remember('101', [['id' => '5', 'name' => 'Alpha', 'roles' => ['admin']]]);

    expect(app(VentSsoIdentityDirectory::class)->membershipsFor('101'))->toBe([['org_id' => '5', 'name' => 'Alpha', 'role' => 'admin']]);
    Http::assertNothingSent();
})->uses(DatabaseTransactions::class);

it('keeps Fake directory state across instances through the cache store', function () {
    $store = cache()->store();
    $orgId = (new FakeIdentityDirectory($store))->createOrganization('sub-1', 'Alpha', 'en');

    expect((new FakeIdentityDirectory($store))->membershipsFor('sub-1'))
        ->toBe([['org_id' => $orgId, 'name' => 'Alpha', 'role' => 'owner']]);
});
