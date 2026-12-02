<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use App\Modules\Accounts\Infrastructure\NullSsoAccountCheck;
use App\Modules\Accounts\Infrastructure\VentSsoAccountCheck;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.13 (H19): a missed `user.deleted` webhook must not keep an account forever. Nightly, every
 * profile not yet erased is asked of ventSSO (Admin API GET /users/{id}). Behind
 * VENTSSO_RECONCILE_LIVE (false: nothing happens). Review S3: a fault must never erase real people —
 * a canary, two phases (≥ 20 h apart), a ratio brake with a hard cap, a circuit breaker, a ceiling.
 */

/** A ventSSO stand-in: the answers given; everyone else exists (or, with $default null, no answer). */
function rcCheck(array $answers, ?bool $default = true, ?ArrayObject $asked = null): SsoAccountCheck
{
    return new class($answers, $default, $asked ?? new ArrayObject) implements SsoAccountCheck
    {
        /** @param array<string, bool|null> $answers */
        public function __construct(private array $answers, private ?bool $default, private ArrayObject $asked) {}

        public function exists(string $sub): ?bool
        {
            $this->asked[] = $sub;

            return array_key_exists($sub, $this->answers) ? $this->answers[$sub] : $this->default;
        }
    };
}

/** Profiles for this test only (others in the shared schema count as erased here); the first is the canary. */
function rcProfiles(int $count): array
{
    DB::table('user_profiles')->whereNull('erased_at')->update(['erased_at' => now()]);
    $subs = array_map(fn () => Tenancy::sub(), range(1, $count));
    foreach ($subs as $i => $sub) {
        Tenancy::profile($sub);
        DB::table('user_profiles')->where('sub', $sub)->update(['updated_at' => now()->subMinutes($i)]);
    }

    return $subs;
}

function rcErased(string $sub): bool
{
    return DB::table('user_profiles')->where('sub', $sub)->value('erased_at') !== null;
}

beforeEach(fn () => config(['venttask.live_flags.ventsso_reconcile' => true]));

it('binds the Null check while VENTSSO_RECONCILE_LIVE is off, and does nothing', function () {
    config(['venttask.live_flags.ventsso_reconcile' => false]);
    expect(app(SsoAccountCheck::class))->toBeInstanceOf(NullSsoAccountCheck::class)
        ->and((new NullSsoAccountCheck)->exists('1'))->toBeNull();
    [$sub] = rcProfiles(1);

    $this->artisan('accounts:reconcile')->assertSuccessful();

    expect(rcErased($sub))->toBeFalse()
        ->and(DB::table('user_profiles')->where('sub', $sub)->value('reconcile_checked_at'))->toBeNull();
});

it('erases only on a second "gone" at least 20 hours after the first, audited as system:reconcile', function () {
    [$canary, $gone, $kept, $unknown] = rcProfiles(4);
    DB::table('user_profiles')->where('sub', $kept)->update(['reconcile_suspect_at' => now()->subDays(3)]);
    app()->instance(SsoAccountCheck::class, rcCheck([$gone => false, $unknown => null]));

    $this->artisan('accounts:reconcile')->assertSuccessful();
    expect(rcErased($gone))->toBeFalse()
        ->and(DB::table('user_profiles')->where('sub', $gone)->value('reconcile_suspect_at'))->not->toBeNull()
        // "exists" clears an old mark; no answer changes nothing
        ->and(DB::table('user_profiles')->where('sub', $kept)->value('reconcile_suspect_at'))->toBeNull()
        ->and(DB::table('user_profiles')->where('sub', $unknown)->value('reconcile_suspect_at'))->toBeNull();

    $this->travel(10)->hours();
    $this->artisan('accounts:reconcile')->assertSuccessful();
    expect(rcErased($gone))->toBeFalse(); // too soon: still only suspected

    $this->travel(11)->hours();
    $audit = Mockery::spy(AuditLog::class);
    app()->instance(AuditLog::class, $audit);
    $this->artisan('accounts:reconcile')->assertSuccessful();
    expect(rcErased($gone))->toBeTrue()
        ->and(DB::table('account_erasures')->where('sub', $gone)->whereNull('done_at')->exists())->toBeTrue()
        ->and(rcErased($canary))->toBeFalse()->and(rcErased($kept))->toBeFalse()->and(rcErased($unknown))->toBeFalse();
    $audit->shouldHaveReceived('record')->once()
        ->withArgs(fn (string $action, ?string $ws, ?string $type, ?string $subject, $before, $after, ?string $actor): bool => $action === 'account.erased' && $subject === $gone && $actor === 'system:reconcile');
});

it('a "gone" between two runs that heard "exists" starts over', function () {
    [, $flaky] = rcProfiles(2);
    app()->instance(SsoAccountCheck::class, rcCheck([$flaky => false]));
    $this->artisan('accounts:reconcile')->assertSuccessful();
    $this->travel(21)->hours();
    app()->instance(SsoAccountCheck::class, rcCheck([]));
    $this->artisan('accounts:reconcile')->assertSuccessful();
    $this->travel(21)->hours();
    app()->instance(SsoAccountCheck::class, rcCheck([$flaky => false]));
    $this->artisan('accounts:reconcile')->assertSuccessful();

    expect(rcErased($flaky))->toBeFalse();
});

it('aborts when the canary (the most recently active account) is not reported as existing', function () {
    [$canary, $gone] = rcProfiles(3);
    DB::table('user_profiles')->where('sub', $gone)->update(['reconcile_suspect_at' => now()->subDays(2)]);
    foreach ([false, null] as $answer) {
        app()->instance(SsoAccountCheck::class, rcCheck([$canary => $answer, $gone => false]));
        $this->artisan('accounts:reconcile')->assertFailed();
        expect(rcErased($gone))->toBeFalse()
            ->and(DB::table('user_profiles')->where('sub', $gone)->value('reconcile_checked_at'))->toBeNull();
    }
});

it('aborts on more "gone" answers than 2 % of the accounts (at least 3), changing nothing', function () {
    $subs = rcProfiles(60); // 2 % of 60 → the floor of 3
    $gone = array_slice($subs, 1, 4);
    foreach ($gone as $sub) {
        DB::table('user_profiles')->where('sub', $sub)->update(['reconcile_suspect_at' => now()->subDays(2)]);
    }
    app()->instance(SsoAccountCheck::class, rcCheck(array_fill_keys($gone, false)));

    $this->artisan('accounts:reconcile')->assertFailed();
    expect(DB::table('user_profiles')->whereIn('sub', $gone)->whereNotNull('erased_at')->count())->toBe(0);

    // Three are within the brake.
    app()->instance(SsoAccountCheck::class, rcCheck(array_fill_keys(array_slice($gone, 0, 3), false)));
    $this->artisan('accounts:reconcile')->assertSuccessful();
    expect(DB::table('user_profiles')->whereIn('sub', $gone)->whereNotNull('erased_at')->count())->toBe(3);
});

it('never erases more than 25 in a run, whatever 2 % would allow', function () {
    $subs = rcProfiles(1400); // 2 % = 28
    $gone = array_slice($subs, 1, 26);
    app()->instance(SsoAccountCheck::class, rcCheck(array_fill_keys($gone, false)));

    $this->artisan('accounts:reconcile')->assertFailed();
    expect(DB::table('user_profiles')->whereIn('sub', $gone)->whereNotNull('reconcile_suspect_at')->count())->toBe(0);
});

it('trips the circuit breaker after five answers in a row are missing', function () {
    $subs = rcProfiles(8);
    DB::table('user_profiles')->where('sub', $subs[7])->update(['reconcile_suspect_at' => now()->subDays(2)]);
    app()->instance(SsoAccountCheck::class, rcCheck([$subs[0] => true, $subs[7] => false], null));

    $this->artisan('accounts:reconcile')->assertFailed();
    expect(rcErased($subs[7]))->toBeFalse();
});

it('asks at most --max-checks accounts a run, the least recently checked first', function () {
    $subs = rcProfiles(5);
    $asked = new ArrayObject;
    app()->instance(SsoAccountCheck::class, rcCheck([], true, $asked));

    $this->artisan('accounts:reconcile', ['--max-checks' => 3])->assertSuccessful();
    $first = $asked->getArrayCopy();
    $this->travel(1)->days();
    $this->artisan('accounts:reconcile', ['--max-checks' => 3])->assertSuccessful();
    $second = array_slice($asked->getArrayCopy(), 3);

    expect($first)->toHaveCount(3)->and($first[0])->toBe($subs[0])
        ->and($second)->toHaveCount(3)->and($second[0])->toBe($subs[0])
        // the two not asked the first night come next
        ->and(array_slice($second, 1))->toEqualCanonicalizing(array_values(array_diff(array_slice($subs, 1), array_slice($first, 1))));
});

it('reads ventSSO\'s answer: only its own not-found body is gone; 200 is there; anything else is unknown', function () {
    config([
        'venttask.ventsso.base_url' => 'https://sso.example.test',
        'venttask.ventsso.admin_client_id' => 'id',
        'venttask.ventsso.admin_client_secret' => 'secret',
    ]);
    Http::fake([
        'sso.example.test/oauth/token' => Http::response(['access_token' => 'tok']),
        'sso.example.test/api/admin/v1/users/41' => Http::response(['error' => 'not_found'], 404),
        'sso.example.test/api/admin/v1/users/42' => Http::response(['data' => ['id' => '42']]),
        'sso.example.test/api/admin/v1/users/43' => Http::response([], 503),
        'sso.example.test/api/admin/v1/users/44' => Http::response('<html>Not Found</html>', 404),
    ]);
    cache()->forget('ventsso-admin-token:admin:users:read');
    $check = app(VentSsoAccountCheck::class);

    expect($check->exists('41'))->toBeFalse()
        ->and($check->exists('42'))->toBeTrue()
        ->and($check->exists('43'))->toBeNull()
        ->and($check->exists('44'))->toBeNull() // a proxy's or a wrong host's 404 is not "gone"
        ->and($check->exists('not-a-ventsso-id'))->toBeNull();
    Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/token') && $request['scope'] === 'admin:users:read');
});

it('does not keep an empty access token', function () {
    config(['venttask.ventsso.base_url' => 'https://sso.example.test']);
    Http::fake(['sso.example.test/oauth/token' => Http::response(['access_token' => ''])]);
    cache()->forget('ventsso-admin-token:admin:users:read');

    expect(app(VentSsoAccountCheck::class)->exists('41'))->toBeNull()
        ->and(cache()->has('ventsso-admin-token:admin:users:read'))->toBeFalse();
});

it('never calls ventSSO while the flag is off', function () {
    config(['venttask.live_flags.ventsso_reconcile' => false]);
    Http::fake();

    expect(app(VentSsoAccountCheck::class)->exists('41'))->toBeNull();
    Http::assertNothingSent();
});

it('runs nightly', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'accounts:reconcile'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('15 2 * * *');
});
