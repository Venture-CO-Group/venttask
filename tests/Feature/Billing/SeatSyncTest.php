<?php

declare(strict_types=1);

use App\Modules\Billing\Application\Actions\RefreshEntitlements;
use App\Modules\Billing\Application\Actions\SyncSeatQuantity;
use App\Modules\Billing\Application\Jobs\RefreshEntitlementsJob;
use App\Modules\Billing\Application\Jobs\SyncSeatQuantityJob;
use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\BillingRefused;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Domain\SeatSyncOutcome;
use App\Modules\Billing\Domain\VentPayUnavailable;
use App\Modules\Billing\Infrastructure\VentPayBilling;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * ventPay v1.33.0 closes the seat gap (HUMAN-QUEUE H6 step 5): the billable seats — Seats::of()['used'],
 * the owner, admins and members, plus the guests above the plan's allowance — follow the membership
 * through PATCH /v1/subscriptions/{id}. A queued, debounced job; the Idempotency-Key is derived from
 * workspace + target quantity + the count of confirmed changes; the entitlement read-back stays the truth.
 */
const VSS_SUB = '0f4b5c6d-1a2b-4c3d-8e9f-a0b1c2d3e4f5';
const VSS_TEAM = '11111111-2222-4333-8444-555555555555';

function vssLive(): void
{
    config([
        'venttask.drivers.billing' => 'ventpay',
        'venttask.ventpay.base_url' => 'https://pay.test',
        'venttask.ventpay.token_url' => 'https://sso.test/oauth/token',
        'venttask.ventpay.resource' => 'https://pay.test',
        'venttask.ventpay.client_id' => 'venttask-test',
        'venttask.ventpay.client_secret' => 'test-only',
        'venttask.ventpay.plans.team' => VSS_TEAM,
    ]);
    app()->forgetInstance(Billing::class);
}

/** @return array<string, mixed> */
function vssEntitlements(int $guestsMax = 10, string $plan = 'team'): array
{
    return ['plan' => $plan, 'status' => 'active', 'access' => 'full', 'valid_until' => '2027-01-13T00:00:00Z', 'etag' => 'e1', 'cancel_at_period_end' => false,
        'features' => ['seats.max' => null, 'projects.active.max' => null, 'guests.max' => $guestsMax, 'storage.gb' => 50, 'file.max_mb' => 250, 'views.calendar' => 1, 'custom_fields.enabled' => 1, 'private_projects.enabled' => 1, 'trash.retention_days' => 30, 'api.enabled' => 0, 'webhooks.enabled' => 0]];
}

/**
 * One router for everything ventPay and ventSSO are asked: PATCH answers come from $patch in order,
 * then (queue empty) a success that echoes the requested quantity.
 *
 * @param  list<mixed>  $patch  Http::response(...) objects
 */
function vssFake(object $test, array $patch = [], ?int $quantity = 3, int $guestsMax = 10, string $plan = 'team', string $state = 'active'): void
{
    // What ventPay answers to the read-back; a test may change these later (Http::fake keeps the first stub).
    config(['vss.quantity' => $quantity, 'vss.guests' => $guestsMax, 'vss.plan' => $plan, 'vss.state' => $state]);
    Http::fake(function (Request $r) use (&$patch, $test) {
        $url = $r->url();
        if (str_starts_with($url, 'https://sso.test/')) {
            return Http::response(['access_token' => 'tok-1', 'expires_in' => 900]);
        }
        if (str_starts_with($url, 'https://pay.test/v1/entitlements')) {
            return Http::response(vssEntitlements((int) config('vss.guests'), (string) config('vss.plan')), 200, ['ETag' => '"'.md5(json_encode(config('vss'))).'"']);
        }
        if ($url === 'https://pay.test/v1/subscriptions/'.VSS_SUB && $r->method() === 'GET') {
            return Http::response(['data' => ['id' => VSS_SUB, 'customer_ref' => $test->ref, 'plan_version_id' => VSS_TEAM, 'state' => config('vss.state'), 'cancel_at_period_end' => false, 'quantity' => config('vss.quantity')]]);
        }
        if ($url === 'https://pay.test/v1/subscriptions/'.VSS_SUB && $r->method() === 'PATCH') {
            return array_shift($patch) ?? Http::response(['data' => ['id' => VSS_SUB, 'plan_version_id' => VSS_TEAM, 'state' => 'active', 'quantity' => $r['quantity'], 'current_period_end' => '2027-12-13T00:00:00Z', 'proration' => ['lines' => []]]]);
        }

        return Http::response(['title' => 'unexpected '.$r->method().' '.$url], 500);
    });
}

function vssProblem(int $status, string $slug): mixed
{
    return Http::response(['type' => 'https://ventpay.app/problems/'.$slug, 'title' => $slug, 'status' => $status], $status);
}

/** The workspace has a running ventPay subscription as the read-back left it. */
function vssSubscribed(object $test, ?int $quantity = 3, int $guestsMax = 10, string $plan = 'team', string $state = 'active', array $patch = []): void
{
    vssLive();
    vssFake($test, $patch, $quantity, $guestsMax, $plan, $state);
    app(RefreshEntitlements::class)->handle($test->ws['id'], VSS_SUB);
}

/** The sequence the mirror is at: the first read-back already moved it (null -> ventPay's quantity is a change). */
function vssChanges(object $test): int
{
    return app(BillingMirror::class)->find($test->ws['id'])['seats_changes'];
}

/** @return list<Request> */
function vssPatches(): array
{
    return Http::recorded(fn (Request $r) => $r->method() === 'PATCH')->map(fn (array $pair) => $pair[0])->values()->all();
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->t = Api::team(); // owner, admin, member, member2 (4 billable) and one guest
    $this->ws = $this->t['ws'];
    $this->ref = 'venttask:ws_'.$this->ws['id'];
});

// ── Which events queue a sync ──────────────────────────────────────────────────────────────────

it('queues one debounced sync when someone joins, leaves, or becomes a guest', function () {
    vssSubscribed($this, quantity: 4);
    event(new MemberJoined($this->ws['id'], $this->t['member2']));
    event(new MemberLeft($this->ws['id'], $this->t['member2'], 0));
    event(new MemberRoleChanged($this->ws['id'], $this->t['member'], 'member', 'guest'));

    // Three events inside the debounce window are one job: it is unique until it starts.
    Queue::assertPushed(SyncSeatQuantityJob::class, 1);
    Queue::assertPushed(SyncSeatQuantityJob::class, fn (SyncSeatQuantityJob $job) => $job->workspaceId === $this->ws['id']
        && $job->delay === config('venttask.ventpay.seats.debounce_seconds') && $job->delay > 0);
    expect(new SyncSeatQuantityJob($this->ws['id']))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('queues a sync for a member who stops being a guest too, but not for admin to member', function () {
    vssSubscribed($this, quantity: 4);
    event(new MemberRoleChanged($this->ws['id'], $this->t['admin'], 'admin', 'member'));
    Queue::assertNotPushed(SyncSeatQuantityJob::class);

    event(new MemberRoleChanged($this->ws['id'], $this->t['guest'], 'guest', 'member'));
    Queue::assertPushed(SyncSeatQuantityJob::class, 1);
});

it('queues nothing with the Null driver or without a subscription', function () {
    Http::fake();
    event(new MemberJoined($this->ws['id'], $this->t['member2'])); // VENTPAY_LIVE off: Null driver
    vssLive();
    event(new MemberJoined($this->ws['id'], $this->t['member2'])); // live, but ventPay never answered: no subscription
    Queue::assertNotPushed(SyncSeatQuantityJob::class);
    Http::assertNothingSent();
});

// ── The sync itself ────────────────────────────────────────────────────────────────────────────

it('sets the quantity to the billable seats with PATCH, keyed by workspace, quantity and sequence', function () {
    vssSubscribed($this, quantity: 3);
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBe(3); // read back, not assumed
    $base = vssChanges($this);

    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Applied);

    $patches = vssPatches();
    expect($patches)->toHaveCount(1);
    expect($patches[0]->data())->toBe(['quantity' => 4]) // owner + admin + 2 members; the guest is within the allowance
        ->and($patches[0]->header('Idempotency-Key')[0])->toBe('venttask-seats-'.hash('sha256', $this->ws['id'].'|'.VSS_SUB.'|4|'.$base))
        ->and($patches[0]->header('Authorization')[0])->toBe('Bearer tok-1');
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_quantity'])->toBe(4)->and($mirror['seats_changes'])->toBe($base + 1);
    $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'billing.seats_changed')->first());
    expect($audit)->not->toBeNull()->and(json_decode((string) $audit->before, true))->toBe(['quantity' => 3])->and(json_decode((string) $audit->after, true))->toBe(['quantity' => 4]);
});

it('counts the guests above the plan allowance as seats, as the Seats query does', function () {
    vssSubscribed($this, quantity: 4, guestsMax: 0);
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Applied);
    expect(vssPatches()[0]->data())->toBe(['quantity' => 5]);
});

it('does nothing when ventPay already has the number', function () {
    vssSubscribed($this, quantity: 4);
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::InSync);
    expect(vssPatches())->toBe([]);
});

it('never goes below one seat', function () {
    vssSubscribed($this, quantity: 4);
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->delete());
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Applied);
    expect(vssPatches()[0]->data())->toBe(['quantity' => 1]);
});

it('skips a workspace with no subscription, a subscription that is not running, or a plan that is not per seat', function (string $plan, string $state, ?string $subscription) {
    vssSubscribed($this, plan: $plan, state: $state);
    if ($subscription === null) {
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('subscriptions_mirror')->where('workspace_id', $this->ws['id'])->update(['subscription_id' => null]));
    }
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Skipped);
    expect(vssPatches())->toBe([]);
})->with([
    'canceled' => ['team', 'canceled', VSS_SUB],
    'incomplete' => ['team', 'incomplete', VSS_SUB],
    'free plan' => ['free', 'active', VSS_SUB],
    'no subscription id' => ['team', 'active', null],
]);

it('does nothing with the Null driver: no call at all', function () {
    Http::fake();
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Skipped);
    Http::assertNothingSent();
});

// ── Idempotency-Key: stable for a retry, new for a new change ───────────────────────────────────

it('retries with the very same key when ventPay did not answer, and moves the sequence only on success', function () {
    vssSubscribed($this, quantity: 3, patch: [Http::response(['title' => 'down'], 503)]);
    $sync = app(SyncSeatQuantity::class);
    $base = vssChanges($this);

    expect(fn () => $sync->handle($this->ws['id']))->toThrow(VentPayUnavailable::class);
    expect(vssChanges($this))->toBe($base);
    expect($sync->handle($this->ws['id']))->toBe(SeatSyncOutcome::Applied);

    $keys = array_map(fn (Request $r) => $r->header('Idempotency-Key')[0], vssPatches());
    expect($keys)->toHaveCount(2)->and($keys[0])->toBe($keys[1])->and($keys[0])->toBe(SyncSeatQuantity::key($this->ws['id'], VSS_SUB, 4, $base));
});

it('derives a new key when the same quantity comes round again', function () {
    vssSubscribed($this, quantity: 3);
    $base = vssChanges($this);
    $sync = app(SyncSeatQuantity::class);
    $sync->handle($this->ws['id']); // 3 -> 4, key (4, seq 0)
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('sub', $this->t['member2'])->update(['role' => 'guest']));
    $sync->handle($this->ws['id']); // 4 -> 3 (a guest inside the allowance takes no seat)
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('sub', $this->t['member2'])->update(['role' => 'member']));
    $sync->handle($this->ws['id']); // 3 -> 4 again

    $keys = array_map(fn (Request $r) => $r->header('Idempotency-Key')[0], vssPatches());
    expect($keys)->toHaveCount(3)->and(array_unique($keys))->toHaveCount(3);
    expect(vssChanges($this))->toBe($base + 3);
});

// ── ventPay's refusals ─────────────────────────────────────────────────────────────────────────

it('takes the 422 codes without throwing and without touching the mirror', function (string $slug) {
    vssSubscribed($this, quantity: 3, patch: [vssProblem(422, $slug)]);
    $base = vssChanges($this);
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Refused);
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_quantity'])->toBe(3)->and($mirror['seats_changes'])->toBe($base);
})->with(['quantity-not-applicable', 'quantity-above-price-tiers']);

it('reads quantity-unchanged as "already there": the mirror catches up, no change is counted', function () {
    vssSubscribed($this, quantity: null, patch: [vssProblem(422, 'quantity-unchanged')]);
    $base = vssChanges($this);
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::InSync);
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_quantity'])->toBe(4)->and($mirror['seats_changes'])->toBe($base);
});

it('defers on a 409 and asks ventPay what the subscription is now', function () {
    vssSubscribed($this, quantity: 3, patch: [vssProblem(409, 'subscription-not-changeable')]);
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Deferred);
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBe(3);
    Queue::assertPushed(RefreshEntitlementsJob::class, fn ($job) => $job->workspaceId === $this->ws['id']);
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_deferred_until']?->isFuture())->toBeTrue();
});

it('the job re-dispatches itself once on a deferral (no release), retries on silence, and is done on everything else', function () {
    vssSubscribed($this, quantity: 3, patch: [vssProblem(409, 'subscription-not-changeable'), Http::response(['title' => 'down'], 503), vssProblem(422, 'quantity-not-applicable')]);
    $defer = (int) config('venttask.ventpay.seats.defer_seconds');
    Cache::lock('laravel_unique_job:'.SyncSeatQuantityJob::class.':'.$this->ws['id'])->forceRelease(); // the job has started: its lock is lifted

    $job = (new SyncSeatQuantityJob($this->ws['id']))->withFakeQueueInteractions();
    $job->handle(app(SyncSeatQuantity::class));
    $job->assertNotReleased(); // one job per workspace: a fresh delayed one replaces it, it does not live on
    Queue::assertPushed(SyncSeatQuantityJob::class, fn (SyncSeatQuantityJob $j) => $j->workspaceId === $this->ws['id'] && $j->delay === $defer);
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_deferred_until']?->isFuture())->toBeTrue();

    $this->travel($defer + 60)->seconds();
    expect(fn () => (new SyncSeatQuantityJob($this->ws['id']))->handle(app(SyncSeatQuantity::class)))->toThrow(VentPayUnavailable::class);

    $done = (new SyncSeatQuantityJob($this->ws['id']))->withFakeQueueInteractions();
    $done->handle(app(SyncSeatQuantity::class));
    $done->assertNotReleased()->assertNotFailed();
    expect(property_exists($job, 'tries'))->toBeFalse() // time-bound, not count-bound
        ->and($job->maxExceptions)->toBe(5) // a non-transient error does not retry for 48 hours
        ->and($job->backoff())->not->toBeEmpty()
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addHours(47)->getTimestamp())->toBeLessThan(now()->addHours(49)->getTimestamp())
        ->and(collect($job->middleware())->contains(fn ($m) => $m instanceof WithoutOverlapping))->toBeTrue();
});

it('a persistent 409 plays out as one job per workspace, not a growing chain', function () {
    $patches = array_fill(0, 20, vssProblem(409, 'subscription-not-changeable'));
    vssSubscribed($this, quantity: 3, patch: $patches);
    $lock = fn () => Cache::lock('laravel_unique_job:'.SyncSeatQuantityJob::class.':'.$this->ws['id'])->forceRelease();
    $queued = fn (string $class) => Queue::pushed($class)->count();

    for ($cycle = 1; $cycle <= 5; $cycle++) {
        $lock(); // the queued job starts: its unique lock lifts, as in production
        (new SyncSeatQuantityJob($this->ws['id']))->handle(app(SyncSeatQuantity::class)); // 409 / still deferred
        $afterJob = $queued(SyncSeatQuantityJob::class);
        app(RefreshEntitlements::class)->handle($this->ws['id']); // the read-back its 409 asked for, with its reconcile
        // The reconcile adds nothing while the deferral lasts; the job left exactly one successor per run.
        expect($queued(SyncSeatQuantityJob::class))->toBe($afterJob)->and($afterJob)->toBe($cycle + 1); // +1: vssSubscribed's own reconcile
    }
    expect(count(vssPatches()))->toBe(1) // ventPay was asked once; the rest waited out the deferral
        ->and($queued(RefreshEntitlementsJob::class))->toBeLessThanOrEqual(1);

    // A real clock: after the window one more attempt, and again exactly one successor.
    $this->travel(config('venttask.ventpay.seats.defer_seconds') + 60)->seconds();
    $lock();
    (new SyncSeatQuantityJob($this->ws['id']))->handle(app(SyncSeatQuantity::class));
    expect(count(vssPatches()))->toBe(2)->and($queued(SyncSeatQuantityJob::class))->toBe(7);
});

// ── The read-back stays the source of truth ────────────────────────────────────────────────────

it('takes the quantity from the ventPay read-back, whatever ventTask last sent', function () {
    vssSubscribed($this, quantity: 3);
    app(SyncSeatQuantity::class)->handle($this->ws['id']);
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBe(4);

    config(['vss.quantity' => 9]); // someone changed it in ventPay
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBe(9);
});

// ── Billing::changeSeatQuantity (the contract) now goes through PATCH ──────────────────────────

it('changeSeatQuantity sends PATCH with the caller\'s key and maps a refusal to 422 billing_refused', function () {
    vssSubscribed($this, patch: [Http::response(['data' => ['id' => VSS_SUB, 'plan_version_id' => VSS_TEAM, 'state' => 'active', 'quantity' => 7, 'current_period_end' => '2027-12-13T00:00:00Z', 'proration' => ['lines' => []]]]), vssProblem(422, 'quantity-not-applicable')]);
    app(Billing::class)->changeSeatQuantity($this->ws['id'], 7, 'seats-key-1');

    $patch = vssPatches()[0];
    expect($patch->data())->toBe(['quantity' => 7])->and($patch->header('Idempotency-Key')[0])->toBe('seats-key-1');
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBe(7);

    expect(fn () => app(Billing::class)->changeSeatQuantity($this->ws['id'], 8, 'seats-key-2'))
        ->toThrow(fn (BillingRefused $e) => expect([$e->getStatusCode(), $e->errorCode()])->toBe([422, 'billing_refused']));
});

// ── Reconcile on every entitlement read-back: a missed event heals itself ───────────────────────

it('queues a sync after a read-back when ventPay\'s quantity is not the billable seats', function () {
    vssSubscribed($this, quantity: 3);
    Queue::assertPushed(SyncSeatQuantityJob::class, fn (SyncSeatQuantityJob $job) => $job->workspaceId === $this->ws['id'] && $job->delay === config('venttask.ventpay.seats.debounce_seconds'));
});

it('queues nothing after a read-back that agrees', function () {
    vssSubscribed($this, quantity: 4);
    Queue::assertNotPushed(SyncSeatQuantityJob::class);
});

it('queues nothing for a subscription that is not running, or a plan that is not per seat', function (string $plan, string $state) {
    vssSubscribed($this, quantity: 1, plan: $plan, state: $state);
    Queue::assertNotPushed(SyncSeatQuantityJob::class);
})->with([['team', 'incomplete'], ['team', 'canceled'], ['free', 'active']]);

it('Free to Team with guests: the target plan\'s guest allowance, as just read back, decides the count', function () {
    // The checkout went out at 4 seats; the Team plan, read back now, allows no guests: the guest is a fifth seat.
    vssSubscribed($this, quantity: 4, guestsMax: 0);
    Queue::assertPushed(SyncSeatQuantityJob::class, 1);
    expect(app(SyncSeatQuantity::class)->billableSeats($this->ws['id']))->toBe(5);
});

it('a join while the subscription was incomplete is picked up when the read-back says it runs', function () {
    vssSubscribed($this, quantity: 1, state: 'incomplete');
    event(new MemberJoined($this->ws['id'], $this->t['member2'])); // queued, but the job skips: not running
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Skipped);

    config(['vss.state' => 'active']);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    Queue::assertPushed(SyncSeatQuantityJob::class, fn (SyncSeatQuantityJob $job) => $job->workspaceId === $this->ws['id']);
});

it('a plan change Team to Business is reconciled with the new plan\'s allowance', function () {
    vssSubscribed($this, quantity: 4);
    Queue::assertNotPushed(SyncSeatQuantityJob::class);

    config(['vss.plan' => 'business', 'vss.guests' => 0]); // ventPay now answers Business, no free guests
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    Queue::assertPushed(SyncSeatQuantityJob::class, 1);
});

it('a lost response heals: ventPay took the change, the read-back brings the mirror up and moves the sequence', function () {
    vssSubscribed($this, quantity: 3, guestsMax: 0, patch: [Http::response(['title' => 'down'], 503)]);
    expect(fn () => app(SyncSeatQuantity::class)->handle($this->ws['id']))->toThrow(VentPayUnavailable::class);
    $base = vssChanges($this);

    config(['vss.quantity' => 5]); // the PATCH had landed; only its answer was lost
    Queue::fake();
    app(RefreshEntitlements::class)->handle($this->ws['id']);

    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_quantity'])->toBe(5)->and($mirror['seats_changes'])->toBe($base + 1); // a new key for the next change
    Queue::assertNotPushed(SyncSeatQuantityJob::class); // 5 is the billable count: nothing left to do
});

it('stores no quantity when ventPay\'s PATCH answer carries none, and the sequence still moves', function () {
    vssSubscribed($this, quantity: 3, patch: [Http::response(['data' => ['id' => VSS_SUB, 'state' => 'active']])]);
    $base = vssChanges($this);
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Applied);
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_quantity'])->toBeNull()->and($mirror['seats_changes'])->toBe($base + 1);
});

// ── Membership changes that raise no MemberJoined / MemberLeft ─────────────────────────────────

it('queues a sync when the ventSSO mirror adds someone, which no existing event announces', function () {
    vssSubscribed($this, quantity: 4);
    $newcomer = Tenancy::sub();
    Tenancy::profile($newcomer);
    Tenancy::join($this->ws, $newcomer, 'member');

    Queue::assertPushed(SyncSeatQuantityJob::class, fn (SyncSeatQuantityJob $job) => $job->workspaceId === $this->ws['id']);
});

it('resolves the ventPay driver without recursing (the app() locator in VentPayBilling)', function () {
    vssLive();
    expect(app(Billing::class))->toBeInstanceOf(VentPayBilling::class)
        ->and(app(SyncSeatQuantity::class))->toBeInstanceOf(SyncSeatQuantity::class);
});

// ── A permanent refusal is remembered, not resent on every read-back ───────────────────────────

it('remembers a refusal: no reconcile job and no second PATCH while subscription, plan version, target and code stand', function (string $slug) {
    vssSubscribed($this, quantity: 3, patch: [vssProblem(422, $slug)]);
    Queue::fake(); // forget the reconcile of the first read-back
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Refused);

    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_refusal_code'])->toBe($slug);

    foreach ([1, 2, 3] as $_) {
        app(RefreshEntitlements::class)->handle($this->ws['id']); // reconcile: 3 != 4, but refused already
        expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Refused);
    }
    Queue::assertNotPushed(SyncSeatQuantityJob::class);
    expect(count(vssPatches()))->toBe(1);

    $audits = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'billing.seats_refused')->get());
    expect($audits)->toHaveCount(1) // surfaced once
        ->and(json_decode((string) $audits[0]->after, true))->toBe(['code' => $slug, 'quantity' => 4]);
})->with(['quantity-not-applicable', 'quantity-above-price-tiers', 'not-proratable-by-day']);

it('tries again when anything the refusal rested on changes: the target, the plan version, the subscription', function () {
    vssSubscribed($this, quantity: 3, patch: [vssProblem(422, 'quantity-above-price-tiers')]);
    app(SyncSeatQuantity::class)->handle($this->ws['id']);
    expect(count(vssPatches()))->toBe(1);

    // the target moves (a guest above the allowance): another number to ask for
    config(['vss.guests' => 0]);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Applied);
    expect(count(vssPatches()))->toBe(2);

    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_refusal_code'])->toBeNull(); // an applied change clears it
});

it('remembers only content 422s: a 400, 403 or 404 is logged and audited, never remembered, and the next reconcile asks again', function (int $status, string $slug) {
    vssSubscribed($this, quantity: 3, patch: [vssProblem($status, $slug)]);
    Queue::fake();
    expect(app(SyncSeatQuantity::class)->handle($this->ws['id']))->toBe(SeatSyncOutcome::Refused);

    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['seats_refusal'])->toBeNull()->and($mirror['seats_refusal_code'])->toBeNull();
    $audits = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'billing.seats_refused')->count());
    expect($audits)->toBe(1);

    app(RefreshEntitlements::class)->handle($this->ws['id']);
    Queue::assertPushed(SyncSeatQuantityJob::class, 1); // retried by the next reconcile
})->with([[400, 'invalid-request'], [403, 'insufficient-scope'], [404, 'not-found']]);

it('forgets a remembered refusal after 24 hours: the reconcile tries once more', function () {
    vssSubscribed($this, quantity: 3, patch: [vssProblem(422, 'quantity-above-price-tiers')]);
    Queue::fake();
    app(SyncSeatQuantity::class)->handle($this->ws['id']);

    $this->travel(23)->hours();
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    Queue::assertNotPushed(SyncSeatQuantityJob::class);

    $this->travel(2)->hours(); // 25 hours after the refusal
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    Queue::assertPushed(SyncSeatQuantityJob::class, 1);
});

it('keeps the unique lock longer than the debounce and the deferral together, from config', function () {
    $job = new SyncSeatQuantityJob($this->ws['id']);
    expect($job->uniqueFor())->toBeGreaterThan((int) config('venttask.ventpay.seats.defer_seconds') + (int) config('venttask.ventpay.seats.debounce_seconds'));
    config(['venttask.ventpay.seats.defer_seconds' => 3600]);
    expect($job->uniqueFor())->toBeGreaterThan(3600 + (int) config('venttask.ventpay.seats.debounce_seconds'));
});

it('the changeSeatQuantity lock is the very lock the job\'s WithoutOverlapping takes', function () {
    $job = (new SyncSeatQuantityJob($this->ws['id']))->withFakeQueueInteractions();
    $middleware = $job->middleware()[0];
    $ran = false;

    $held = Cache::lock(SyncSeatQuantityJob::lockName($this->ws['id']), 60);
    expect($held->get())->toBeTrue();
    $middleware->handle($job, function () use (&$ran) {
        $ran = true;
    });
    expect($ran)->toBeFalse(); // the middleware found the helper's lock taken: one key, not two that look alike
    $held->release();

    $middleware->handle($job, function () use (&$ran) {
        $ran = true;
    });
    expect($ran)->toBeTrue();
});
