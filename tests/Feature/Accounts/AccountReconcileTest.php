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
 * profile not yet erased is asked of ventSSO — in batches (owner decision 2026-12-02: ventSSO v1.12
 * POST /api/admin/v1/users/exists, ≤ 500 ids, scope admin:users:exists). Behind
 * VENTSSO_RECONCILE_LIVE (false: nothing happens). Review S3: a fault must never erase real people —
 * a canary, two phases (≥ 20 h apart), a ratio brake with a hard cap, a circuit breaker, a ceiling;
 * a batch without a usable answer stops the run.
 */

/**
 * A ventSSO stand-in: the answers given; everyone else exists (or, with $default null, no answer).
 * $asked collects every sub asked, $batches each batch's size; $failBatch makes that batch (1-based) unusable.
 */
function rcCheck(array $answers, ?bool $default = true, ?ArrayObject $asked = null, ?ArrayObject $batches = null, ?int $failBatch = null): SsoAccountCheck
{
    return new class($answers, $default, $asked ?? new ArrayObject, $batches ?? new ArrayObject, $failBatch) implements SsoAccountCheck
    {
        /** @param array<string, bool|null> $answers */
        public function __construct(private array $answers, private ?bool $default, private ArrayObject $asked, private ArrayObject $batches, private ?int $failBatch) {}

        public function existsMany(array $subs): ?array
        {
            $this->batches[] = count($subs);
            if ($this->failBatch === count($this->batches)) {
                return null;
            }
            $out = [];
            foreach ($subs as $sub) {
                $this->asked[] = $sub;
                $out[$sub] = array_key_exists($sub, $this->answers) ? $this->answers[$sub] : $this->default;
            }

            return $out;
        }
    };
}

/** Profiles for this test only (others in the shared schema count as erased here); the first is the canary. */
function rcProfiles(int $count): array
{
    DB::table('user_profiles')->whereNull('erased_at')->update(['erased_at' => now()]);
    // ventSSO ids (numeric): only those can be the canary.
    $subs = [];
    while (count($subs) < $count) {
        $subs[(string) random_int(10 ** 12, 10 ** 17)] = true;
    }
    $subs = array_map('strval', array_keys($subs));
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
        ->and((new NullSsoAccountCheck)->existsMany(['1']))->toBeNull();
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

it('picks as canary the newest profile with a ventSSO id — never a non-numeric sub or one without updated_at', function () {
    [$canary] = rcProfiles(3);
    $local = Tenancy::sub(); // not a ventSSO id
    Tenancy::profile($local);
    DB::table('user_profiles')->where('sub', $local)->update(['updated_at' => now()->addHour()]);
    $undated = '99999999999999999';
    Tenancy::profile($undated);
    DB::table('user_profiles')->where('sub', $undated)->update(['updated_at' => null]);
    $asked = new ArrayObject;
    app()->instance(SsoAccountCheck::class, rcCheck([$local => false, $undated => false], true, $asked));

    $this->artisan('accounts:reconcile')->assertSuccessful();
    expect($asked->getArrayCopy()[0])->toBe($canary);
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
    $subs = rcProfiles(12); // 11 asked after the canary, one answered: at least five in a row are not
    DB::table('user_profiles')->where('sub', $subs[11])->update(['reconcile_suspect_at' => now()->subDays(2)]);
    app()->instance(SsoAccountCheck::class, rcCheck([$subs[0] => true, $subs[11] => false], null));

    $this->artisan('accounts:reconcile')->assertFailed();
    expect(rcErased($subs[11]))->toBeFalse();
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

it('asks ventSSO in batches of at most 500, the canary alone first', function () {
    rcProfiles(1102);
    $batches = new ArrayObject;
    app()->instance(SsoAccountCheck::class, rcCheck([], true, null, $batches));

    $this->artisan('accounts:reconcile')->assertSuccessful();

    // Parallel suites may commit a few more profiles meanwhile: the shape, not the exact tail.
    $sizes = $batches->getArrayCopy();
    expect($sizes[0])->toBe(1)
        ->and(max($sizes))->toBe(500)
        ->and(array_sum($sizes))->toBeGreaterThanOrEqual(1102)
        ->and(array_slice($sizes, 1, -1))->each->toBe(500);
});

it('stops and erases nobody when a batch has no usable answer', function () {
    $subs = rcProfiles(700);
    $gone = $subs[1];
    DB::table('user_profiles')->where('sub', $gone)->update(['reconcile_suspect_at' => now()->subDays(2)]);
    foreach ([1, 3] as $failing) { // the canary's question, or a later batch
        app()->instance(SsoAccountCheck::class, rcCheck([$gone => false], true, null, null, $failing));
        $this->artisan('accounts:reconcile')->assertFailed();
        expect(rcErased($gone))->toBeFalse()
            ->and(DB::table('user_profiles')->whereIn('sub', $subs)->whereNotNull('reconcile_checked_at')->count())->toBe(0);
    }
});

function rcLive(): void
{
    config([
        'venttask.ventsso.base_url' => 'https://sso.example.test',
        'venttask.ventsso.admin_client_id' => 'id',
        'venttask.ventsso.admin_client_secret' => 'secret',
    ]);
    cache()->forget('ventsso-admin-token:admin:users:exists');
}

it('reads ventSSO\'s batch answer (POST /users/exists, scope admin:users:exists)', function () {
    rcLive();
    Http::fake([
        'sso.example.test/oauth/token' => Http::response(['access_token' => 'tok']),
        'sso.example.test/api/admin/v1/users/exists' => Http::response(['data' => ['41' => false, '42' => true]]),
    ]);

    expect(app(VentSsoAccountCheck::class)->existsMany(['41', '42', 'not-a-ventsso-id']))
        ->toBe(['41' => false, '42' => true, 'not-a-ventsso-id' => null]);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/token') && $request['scope'] === 'admin:users:exists');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/admin/v1/users/exists') && $request['ids'] === [41, 42]);
});

it('treats a non-200 or a malformed answer as no answer for the whole batch', function (int $status, mixed $body) {
    rcLive();
    Http::fake([
        'sso.example.test/oauth/token' => Http::response(['access_token' => 'tok']),
        'sso.example.test/api/admin/v1/users/exists' => Http::response($body, $status),
    ]);

    expect(app(VentSsoAccountCheck::class)->existsMany(['41', '42']))->toBeNull();
})->with([
    'not found' => [404, ['error' => 'not_found']],
    'forbidden (scope missing)' => [403, ['error' => 'insufficient_scope']],
    'server error' => [503, []],
    'html' => [200, '<html>ok</html>'],
    'no data' => [200, ['ids' => []]],
    'an id missing' => [200, ['data' => ['41' => false]]],
    'not a boolean' => [200, ['data' => ['41' => 'gone', '42' => true]]],
]);

it('refuses more than 500 in one question', function () {
    rcLive();
    Http::fake();

    expect(fn () => app(VentSsoAccountCheck::class)->existsMany(array_map('strval', range(1, 501))))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('does not keep an empty access token', function () {
    rcLive();
    Http::fake(['sso.example.test/oauth/token' => Http::response(['access_token' => ''])]);

    expect(app(VentSsoAccountCheck::class)->existsMany(['41']))->toBeNull()
        ->and(cache()->has('ventsso-admin-token:admin:users:exists'))->toBeFalse();
});

it('never calls ventSSO while the flag is off', function () {
    config(['venttask.live_flags.ventsso_reconcile' => false]);
    Http::fake();

    expect(app(VentSsoAccountCheck::class)->existsMany(['41']))->toBeNull();
    Http::assertNothingSent();
});

it('runs nightly', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'accounts:reconcile'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('15 2 * * *');
});
