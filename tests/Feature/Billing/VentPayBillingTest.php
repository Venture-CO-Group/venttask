<?php

declare(strict_types=1);

use App\Modules\Billing\Application\Actions\RefreshEntitlements;
use App\Modules\Billing\Application\Jobs\RefreshEntitlementsJob;
use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\BillingRefused;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Domain\EntitlementMapping;
use App\Modules\Billing\Domain\VentPayUnavailable;
use App\Modules\Billing\Infrastructure\NullBilling;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.1 (spec 16, ADR-0013): the ventPay driver — entitlements by customer_ref venttask:ws_<id>, read
 * back with the ETag, the last known snapshot for 72 hours while ventPay does not answer, then the
 * Free profile (as for revoked, no plan, or a confirmed non-customer); the defaults only before ventPay
 * ever answered; seats through the subscription change. Zero credentials outside the test, no stray call.
 */
const VPB_SUB = '0f4b5c6d-1a2b-4c3d-8e9f-a0b1c2d3e4f5';
const VPB_TEAM = '11111111-2222-4333-8444-555555555555';

function vpbLive(): void
{
    config([
        'venttask.drivers.billing' => 'ventpay',
        'venttask.ventpay.base_url' => 'https://pay.test',
        'venttask.ventpay.token_url' => 'https://sso.test/oauth/token',
        'venttask.ventpay.resource' => 'https://pay.test',
        'venttask.ventpay.client_id' => 'venttask-test',
        'venttask.ventpay.client_secret' => 'test-only',
        'venttask.ventpay.plans.team' => VPB_TEAM,
    ]);
    app()->forgetInstance(Billing::class);
}

/** @param  array<string, mixed>  $body */
function vpbEntitlements(array $body = [], string $etag = '"e1"'): array
{
    return [...['plan' => 'team', 'status' => 'active', 'access' => 'full', 'valid_until' => '2027-01-13T00:00:00Z', 'etag' => trim($etag, '"'), 'cancel_at_period_end' => false,
        'features' => ['seats.max' => null, 'projects.active.max' => null, 'guests.max' => 10, 'storage.gb' => 50, 'file.max_mb' => 250, 'views.calendar' => 1, 'custom_fields.enabled' => 1, 'private_projects.enabled' => 1, 'trash.retention_days' => 30, 'api.enabled' => 0, 'webhooks.enabled' => 0]], ...$body];
}

beforeEach(function () {
    Http::preventStrayRequests();
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->ref = 'venttask:ws_'.$this->ws['id'];
});

it('stays the Null driver with the live switch off: the defaults, no call', function () {
    expect(app(Billing::class))->toBeInstanceOf(NullBilling::class)
        ->and(app(Billing::class)->entitlementsFor($this->ws['id'])->values)->toBe(config('venttask.default_entitlements'));
});

it('serves the defaults while nothing is known yet, and asks ventPay in the background', function () {
    vpbLive();
    Queue::fake();
    expect(app(Billing::class)->entitlementsFor($this->ws['id'])->values)->toBe(config('venttask.default_entitlements'));
    Queue::assertPushed(RefreshEntitlementsJob::class, fn (RefreshEntitlementsJob $job) => $job->workspaceId === $this->ws['id'] && $job->subscriptionHint === null);
});

it('reads the snapshot back with a service token and maps it onto the workspace\'s entitlements', function () {
    vpbLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::response(vpbEntitlements(), 200, ['ETag' => '"e1"']),
    ]);
    app(RefreshEntitlements::class)->handle($this->ws['id']);

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://sso.test/oauth/token') && $r['grant_type'] === 'client_credentials'
        && $r['resource'] === 'https://pay.test' && str_contains((string) $r['scope'], 'ventpay:entitlements.read'));
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://pay.test/v1/entitlements?customer_ref='.rawurlencode($this->ref))
        && $r->hasHeader('Authorization', 'Bearer tok-1') && ! $r->hasHeader('If-None-Match'));

    Queue::fake(); // fresh: no further read-back is queued
    $values = app(Billing::class)->entitlementsFor($this->ws['id'])->values;
    expect($values['seats.max'])->toBe(EntitlementMapping::UNLIMITED)
        ->and($values['guests.max'])->toBe(10)
        ->and($values['storage.gb'])->toBe(50)
        ->and($values['views.calendar'])->toBeTrue()
        ->and($values['api.enabled'])->toBeFalse()
        ->and($values['webhooks.enabled'])->toBeFalse()
        // not sent by ventPay: its default (fails open)
        ->and($values['public_board_links.enabled'])->toBe(config('venttask.default_entitlements')['public_board_links.enabled']);
    Queue::assertNothingPushed();
    $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'billing.plan_changed')->first());
    expect($audit)->not->toBeNull()->and(json_decode((string) $audit->after, true))->toBe(['plan' => 'team', 'access' => 'full']);
});

it('asks again with the stored ETag; a 304 keeps the snapshot and renews it', function () {
    vpbLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::sequence()->push(vpbEntitlements(), 200, ['ETag' => '"e1"'])->push(null, 304, ['ETag' => '"e1"']),
    ]);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    $this->travel(2)->days();
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    $this->travel(2)->days(); // 4 days after the first answer, 2 after the 304

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v1/entitlements') && $r->hasHeader('If-None-Match', '"e1"'));
    Queue::fake();
    expect(app(Billing::class)->entitlementsFor($this->ws['id'])->int('guests.max'))->toBe(10);
});

it('keeps the last known snapshot for 72 hours while ventPay does not answer, then the Free profile', function () {
    vpbLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::sequence()->push(vpbEntitlements(), 200, ['ETag' => '"e1"'])->whenEmpty(Http::response(['title' => 'down'], 503)),
    ]);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    $this->travel(71)->hours();
    expect(fn () => app(RefreshEntitlements::class)->handle($this->ws['id']))->toThrow(VentPayUnavailable::class);
    Queue::fake();
    expect(app(Billing::class)->entitlementsFor($this->ws['id'])->int('guests.max'))->toBe(10);

    $this->travel(2)->hours(); // 73 hours after the last answer
    expect(app(Billing::class)->entitlementsFor($this->ws['id'])->values)->toBe(config('venttask.free_entitlements'));
});

it('never takes anything away on a 404: the snapshot stays as it was', function () {
    vpbLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::sequence()->push(vpbEntitlements(), 200, ['ETag' => '"e1"'])->push(['type' => 'https://ventpay.app/problems/not-found'], 404),
    ]);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['plan'])->toBe('team')->and($mirror['features']['guests.max'])->toBe(10);
});

it('takes a 404 for a workspace ventPay never knew as "not a customer": the Free profile, not the defaults', function () {
    vpbLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::response(['type' => 'https://ventpay.app/problems/not-found'], 404),
    ]);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['plan'])->toBeNull()->and($mirror['synced_at'])->not->toBeNull();
    Queue::fake();
    expect(app(Billing::class)->entitlementsFor($this->ws['id'])->values)->toBe(config('venttask.free_entitlements'));
});

it('keeps the Free profile within spec 16\'s Free column and every key the defaults know', function () {
    $free = config('venttask.free_entitlements');
    expect(array_keys($free))->toEqualCanonicalizing(array_keys(config('venttask.default_entitlements')))
        ->and($free['seats.max'])->toBe(5)->and($free['projects.active.max'])->toBe(5)->and($free['guests.max'])->toBe(2)
        ->and($free['storage.gb'])->toBe(2)->and($free['file.max_mb'])->toBe(25)->and($free['trash.retention_days'])->toBe(30)
        ->and($free['custom_fields.enabled'])->toBeFalse()->and($free['private_projects.enabled'])->toBeFalse()
        ->and($free['api.enabled'])->toBeFalse()->and($free['webhooks.enabled'])->toBeFalse();
});

it('falls back to the Free profile for a revoked snapshot or one without a plan', function (array $body) {
    vpbLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::response(vpbEntitlements($body), 200, ['ETag' => '"e2"']),
    ]);
    app(RefreshEntitlements::class)->handle($this->ws['id']);
    Queue::fake();
    expect(app(Billing::class)->entitlementsFor($this->ws['id'])->values)->toBe(config('venttask.free_entitlements'));
})->with([
    'revoked' => [['access' => 'revoked', 'features' => []]],
    'no plan' => [['plan' => null, 'status' => 'none']],
]);

it('calls nothing without credentials (fails closed)', function () {
    vpbLive();
    config(['venttask.ventpay.client_secret' => '']);
    Http::fake();
    expect(fn () => app(RefreshEntitlements::class)->handle($this->ws['id']))->toThrow(VentPayUnavailable::class);
    Http::assertNothingSent();
});

it('keeps a subscription a signed event named only when ventPay says it is this workspace\'s', function () {
    vpbLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::response(vpbEntitlements(), 200, ['ETag' => '"e1"']),
        'pay.test/v1/subscriptions/'.VPB_SUB => Http::sequence()
            ->push(['data' => ['id' => VPB_SUB, 'customer_ref' => 'ventcookie:tenant_1', 'plan_version_id' => VPB_TEAM, 'state' => 'active', 'cancel_at_period_end' => false]])
            ->push(['data' => ['id' => VPB_SUB, 'customer_ref' => $this->ref, 'plan_version_id' => VPB_TEAM, 'state' => 'active', 'cancel_at_period_end' => false]]),
    ]);
    app(RefreshEntitlements::class)->handle($this->ws['id'], VPB_SUB);
    expect(app(BillingMirror::class)->find($this->ws['id'])['subscription_id'])->toBeNull();

    app(RefreshEntitlements::class)->handle($this->ws['id'], VPB_SUB);
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['subscription_id'])->toBe(VPB_SUB)->and($mirror['subscription_state'])->toBe('active')->and($mirror['plan_version_id'])->toBe(VPB_TEAM);
});

function vpbSubscribed(object $test): void
{
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/entitlements*' => Http::response(vpbEntitlements(), 200, ['ETag' => '"e1"']),
        // GET and PATCH share the URL: the sequence answers the read-back first (a GET), then the two seat changes.
        'pay.test/v1/subscriptions/'.VPB_SUB => Http::sequence()
            ->push(['data' => ['id' => VPB_SUB, 'customer_ref' => $test->ref, 'plan_version_id' => VPB_TEAM, 'state' => 'active', 'cancel_at_period_end' => false, 'quantity' => 3]])
            ->push(['data' => ['id' => VPB_SUB, 'plan_version_id' => VPB_TEAM, 'state' => 'active', 'quantity' => 7, 'current_period_end' => '2027-12-13T00:00:00Z', 'proration' => ['lines' => []]]])
            ->push(['type' => 'https://ventpay.app/problems/quantity-not-applicable', 'title' => 'This price carries no seats.', 'status' => 422], 422),
    ]);
    app(RefreshEntitlements::class)->handle($test->ws['id'], VPB_SUB);
}

it('changes the seat quantity on the running subscription, with the caller\'s Idempotency-Key', function () {
    Queue::fake(); // the read-back's reconcile would queue a sync; this test drives the change itself
    vpbLive();
    vpbSubscribed($this);
    app(Billing::class)->changeSeatQuantity($this->ws['id'], 7, 'seats-key-1');

    // ventPay 1.33.0: PATCH /v1/subscriptions/{id} {quantity} — the plan version stays, so none is sent.
    Http::assertSent(fn (Request $r) => $r->url() === 'https://pay.test/v1/subscriptions/'.VPB_SUB && $r->method() === 'PATCH'
        && $r->hasHeader('Idempotency-Key', 'seats-key-1')
        && $r->data() === ['quantity' => 7]);
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBe(7);

    // ventPay refusing (a price that carries no seats) is a 422.
    expect(fn () => app(Billing::class)->changeSeatQuantity($this->ws['id'], 8, 'seats-key-2'))
        ->toThrow(fn (BillingRefused $e) => expect([$e->getStatusCode(), $e->errorCode()])->toBe([422, 'billing_refused']));
});

it('changes no seats without a running subscription', function () {
    vpbLive();
    Http::fake();
    app(Billing::class)->changeSeatQuantity($this->ws['id'], 7, 'seats-key-1');
    Http::assertNothingSent();
});
