<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use App\Modules\Accounts\Infrastructure\NullSsoAccountCheck;
use App\Modules\Accounts\Infrastructure\VentSsoAccountCheck;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.13 (H19): a missed `user.deleted` webhook must not keep an account forever. Nightly, every
 * profile not yet erased is asked of ventSSO (Admin API GET /users/{id}); a 404 erases it like the
 * webhook would. Behind VENTSSO_RECONCILE_LIVE (false: the Null check knows nothing and erases nobody).
 */
it('binds the Null check while VENTSSO_RECONCILE_LIVE is off, and it erases nobody', function () {
    expect(config('venttask.live_flags.ventsso_reconcile'))->toBeFalse()
        ->and(app(SsoAccountCheck::class))->toBeInstanceOf(NullSsoAccountCheck::class)
        ->and((new NullSsoAccountCheck)->exists('1'))->toBeNull();

    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    $this->artisan('accounts:reconcile')->assertSuccessful();

    expect(DB::table('user_profiles')->where('sub', $sub)->value('erased_at'))->toBeNull();
});

it('erases the accounts ventSSO no longer knows, and only those', function () {
    [$gone, $kept, $unknown, $erased] = [Tenancy::sub(), Tenancy::sub(), Tenancy::sub(), Tenancy::sub()];
    foreach ([$gone, $kept, $unknown, $erased] as $sub) {
        Tenancy::profile($sub);
    }
    DB::table('user_profiles')->where('sub', $erased)->update(['erased_at' => now()]);
    $asked = new ArrayObject;
    app()->instance(SsoAccountCheck::class, new class([$gone => false, $kept => true, $erased => false], $asked) implements SsoAccountCheck
    {
        /** @param array<string, bool> $answers */
        public function __construct(private array $answers, private ArrayObject $asked) {}

        public function exists(string $sub): ?bool
        {
            $this->asked[] = $sub;

            return $this->answers[$sub] ?? null; // $unknown: ventSSO did not answer
        }
    });

    $this->artisan('accounts:reconcile')->assertSuccessful();

    expect(DB::table('user_profiles')->where('sub', $gone)->value('erased_at'))->not->toBeNull()
        ->and(DB::table('account_erasures')->where('sub', $gone)->whereNull('done_at')->exists())->toBeTrue()
        ->and(DB::table('user_profiles')->where('sub', $kept)->value('erased_at'))->toBeNull()
        ->and(DB::table('user_profiles')->where('sub', $unknown)->value('erased_at'))->toBeNull()
        ->and($asked->getArrayCopy())->not->toContain($erased)->toContain($gone);
});

it('erases nobody when an implausible number of accounts is reported gone', function () {
    $subs = array_map(fn () => Tenancy::sub(), range(1, 26));
    foreach ($subs as $sub) {
        Tenancy::profile($sub);
    }
    app()->instance(SsoAccountCheck::class, new class implements SsoAccountCheck
    {
        public function exists(string $sub): ?bool
        {
            return false;
        }
    });

    $this->artisan('accounts:reconcile')->assertFailed();

    expect(DB::table('user_profiles')->whereIn('sub', $subs)->whereNotNull('erased_at')->count())->toBe(0);
});

it('reads ventSSO\'s answer: 404 is gone, 200 is there, anything else is unknown', function () {
    config([
        'venttask.live_flags.ventsso_reconcile' => true,
        'venttask.ventsso.base_url' => 'https://sso.example.test',
        'venttask.ventsso.admin_client_id' => 'id',
        'venttask.ventsso.admin_client_secret' => 'secret',
    ]);
    Http::fake([
        'sso.example.test/oauth/token' => Http::response(['access_token' => 'tok']),
        'sso.example.test/api/admin/v1/users/41' => Http::response([], 404),
        'sso.example.test/api/admin/v1/users/42' => Http::response(['data' => ['id' => '42']]),
        'sso.example.test/api/admin/v1/users/43' => Http::response([], 503),
    ]);
    cache()->forget('ventsso-admin-token:admin:users:read');
    $check = app(VentSsoAccountCheck::class);

    expect($check->exists('41'))->toBeFalse()
        ->and($check->exists('42'))->toBeTrue()
        ->and($check->exists('43'))->toBeNull()
        ->and($check->exists('not-a-ventsso-id'))->toBeNull();
    Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/token') && $request['scope'] === 'admin:users:read');
});

it('never calls ventSSO while the flag is off', function () {
    Http::fake();

    expect(app(VentSsoAccountCheck::class)->exists('41'))->toBeNull();
    Http::assertNothingSent();
});

it('runs nightly', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'accounts:reconcile'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('15 2 * * *');
});
