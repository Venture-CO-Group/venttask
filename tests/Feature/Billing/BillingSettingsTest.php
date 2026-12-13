<?php

declare(strict_types=1);

use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\Contracts\Billing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.1 (spec 16): Settings · Billing — the owner starts ventPay's hosted checkout or opens its card
 * page; everyone else gets 404. No price, no card data in ventTask; the plan version comes from config.
 */
const VPS_TEAM = '11111111-2222-4333-8444-555555555555';
const VPS_SUBSCRIPTION = '0f4b5c6d-1a2b-4c3d-8e9f-a0b1c2d3e4f5';

function vpsLive(): void
{
    config([
        'venttask.drivers.billing' => 'ventpay',
        'venttask.ventpay.base_url' => 'https://pay.test',
        'venttask.ventpay.token_url' => 'https://sso.test/oauth/token',
        'venttask.ventpay.client_id' => 'venttask-test',
        'venttask.ventpay.client_secret' => 'test-only',
        'venttask.ventpay.plans' => ['team' => VPS_TEAM, 'business' => ''],
        'venttask.ventpay.hosted_origins' => ['https://pay.test', 'https://checkout.stripe.test', 'https://billing.stripe.test'],
    ]);
    app()->forgetInstance(Billing::class);
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
});

it('shows the page and the overview to the owner only — 404 for admins, members and guests', function () {
    $this->get("/w/{$this->ws['slug']}/settings/billing")->assertOk();
    $this->getJson(Api::url($this->ws, 'billing'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    foreach (['admin', 'member', 'guest'] as $role) {
        $this->actingAs(Api::user($this->t[$role]));
        $this->get("/w/{$this->ws['slug']}/settings/billing")->assertNotFound();
        $this->getJson(Api::url($this->ws, 'billing'))->assertNotFound();
        $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'], Api::key())->assertNotFound();
        $this->postJson(Api::url($this->ws, 'billing/portal'), [], Api::key())->assertNotFound();
    }
});

it('says billing is not connected while VENTPAY_LIVE is off, and refuses a checkout without calling out', function () {
    expect($this->getJson(Api::url($this->ws, 'billing'))->json('data'))->toMatchArray(['connected' => false, 'plan' => null, 'plans' => [['key' => 'team', 'available' => false], ['key' => 'business', 'available' => false]]]);
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'], Api::key())->assertStatus(409)->assertJsonPath('code', 'billing_not_connected');
    $this->postJson(Api::url($this->ws, 'billing/portal'), [], Api::key())->assertStatus(409)->assertJsonPath('code', 'billing_not_connected');
});

it('starts ventPay\'s hosted checkout for the configured plan version and hands back its address', function () {
    vpsLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/checkout-sessions' => Http::response(['data' => ['id' => 'cs-1', 'status' => 'open', 'url' => 'https://checkout.stripe.test/c/pay_1', 'expires_at' => null, 'customer_id' => 'c1', 'subscription_id' => VPS_SUBSCRIPTION, 'subscription_state' => 'incomplete', 'billing_missing' => []]], 201),
    ]);
    $key = Api::key();
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'HUF'], $key)
        ->assertCreated()->assertJsonPath('data.url', 'https://checkout.stripe.test/c/pay_1')->assertHeader('Cache-Control', 'no-store, private');

    $back = url("/w/{$this->ws['slug']}/settings/billing");
    Http::assertSent(fn (Request $r) => $r->url() === 'https://pay.test/v1/checkout-sessions'
        && $r->hasHeader('Idempotency-Key', 'venttask-checkout-'.hash('sha256', $this->ws['id'].'|'.$key['Idempotency-Key']))
        && $r['customer_ref'] === 'venttask:ws_'.$this->ws['id'] && $r['plan_version_id'] === VPS_TEAM && $r['currency'] === 'HUF' && $r['interval'] === 'year'
        && $r['success_url'] === $back.'?checkout=done' && $r['cancel_url'] === $back.'?checkout=cancelled'
        && $r['customer']['name'] === 'Alpha' && ! isset($r['amount']) && ! isset($r['price']));
    $mirror = app(BillingMirror::class)->find($this->ws['id']);
    expect($mirror['subscription_id'])->toBe(VPS_SUBSCRIPTION)->and($mirror['subscription_state'])->toBe('incomplete')->and($mirror['plan'])->toBeNull();
    expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'billing.checkout_started')->count()))->toBe(1);

    // The hosted address is a bearer link to a payment page: the idempotency store keeps no copy, and a
    // replay of the same key asks for a new request instead of handing it out again.
    $stored = DB::table('idempotency_keys')->where('key', $key['Idempotency-Key'])->first();
    expect($stored)->not->toBeNull()->and($stored->response_body)->toBeNull();
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'HUF'], $key)
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_not_replayable');
    Http::assertSentCount(2); // the token and one checkout — the replay never reached ventPay
});

it('refuses a plan that is not offered, an unknown currency and a missing Idempotency-Key', function () {
    vpsLive();
    Http::fake();
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'business', 'currency' => 'EUR'], Api::key())->assertStatus(422)->assertJsonPath('code', 'plan_unavailable');
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'enterprise', 'currency' => 'EUR'], Api::key())->assertStatus(422)->assertJsonValidationErrors('plan');
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'GBP'], Api::key())->assertStatus(422)->assertJsonValidationErrors('currency');
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
    Http::assertNothingSent();
});

it('maps ventPay\'s refusals and silence onto the workspace\'s answers', function (int $status, array $problem, int $expected, string $code) {
    vpsLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/checkout-sessions' => Http::response($problem, $status),
    ]);
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'], Api::key())->assertStatus($expected)->assertJsonPath('code', $code);
})->with([
    'already held' => [409, ['type' => 'https://ventpay.app/problems/subscription-already-held'], 409, 'subscription_exists'],
    'no price in this currency' => [422, ['type' => 'https://ventpay.app/problems/plan-price-not-found'], 422, 'plan_unavailable'],
    'down' => [503, ['title' => 'down'], 503, 'billing_unreachable'],
]);

it('opens ventPay\'s card page, and says so when there is no billing account yet', function () {
    vpsLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/billing-portal-sessions' => Http::sequence()
            ->push(['data' => ['url' => 'https://billing.stripe.test/p/session_1']], 201)
            ->push(['type' => 'https://ventpay.app/problems/not-found'], 404),
    ]);
    $key = Api::key();
    $this->postJson(Api::url($this->ws, 'billing/portal'), [], $key)->assertCreated()->assertJsonPath('data.url', 'https://billing.stripe.test/p/session_1');
    expect(DB::table('idempotency_keys')->where('key', $key['Idempotency-Key'])->value('response_body'))->toBeNull();
    $this->postJson(Api::url($this->ws, 'billing/portal'), [], $key)->assertStatus(409)->assertJsonPath('code', 'idempotency_not_replayable');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://pay.test/v1/billing-portal-sessions'
        && $r['customer_ref'] === 'venttask:ws_'.$this->ws['id'] && $r['return_url'] === url("/w/{$this->ws['slug']}/settings/billing") && $r->hasHeader('Idempotency-Key'));
    $this->postJson(Api::url($this->ws, 'billing/portal'), [], Api::key())->assertStatus(409)->assertJsonPath('code', 'no_billing_account');
});

// ── ventPay v1.33.0: hosted_url first, url as the fallback; the seat count at checkout ─────────────

it('hands back ventPay\'s own /r/ link (hosted_url) for checkout and card page, the provider url only as a fallback', function (array $data, ?string $expected) {
    vpsLive();
    $checkout = ['id' => 'cs-1', 'status' => 'open', 'expires_at' => null, 'customer_id' => 'c1', 'subscription_id' => VPS_SUBSCRIPTION, 'subscription_state' => 'incomplete', 'billing_missing' => []];
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/checkout-sessions' => Http::response(['data' => [...$checkout, ...$data]], 201),
        'pay.test/v1/billing-portal-sessions' => Http::response(['data' => $data], 201),
    ]);
    $response = $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'HUF'], Api::key());
    $expected === null ? $response->assertStatus(503)->assertJsonPath('code', 'billing_unreachable') : $response->assertCreated()->assertJsonPath('data.url', $expected);

    $portal = $this->postJson(Api::url($this->ws, 'billing/portal'), [], Api::key());
    $expected === null ? $portal->assertStatus(503)->assertJsonPath('code', 'billing_unreachable') : $portal->assertCreated()->assertJsonPath('data.url', $expected);
})->with([
    'hosted_url preferred' => [['hosted_url' => 'https://pay.test/r/tok-1', 'url' => 'https://checkout.stripe.test/c/pay_1'], 'https://pay.test/r/tok-1'],
    'hosted_url absent: url' => [['url' => 'https://checkout.stripe.test/c/pay_1'], 'https://checkout.stripe.test/c/pay_1'],
    'hosted_url null: url' => [['hosted_url' => null, 'url' => 'https://checkout.stripe.test/c/pay_1'], 'https://checkout.stripe.test/c/pay_1'],
    'hosted_url empty: url' => [['hosted_url' => '', 'url' => 'https://checkout.stripe.test/c/pay_1'], 'https://checkout.stripe.test/c/pay_1'],
    'hosted_url not https: refused, no fallback' => [['hosted_url' => 'http://pay.test/r/tok-1', 'url' => 'https://checkout.stripe.test/c/pay_1'], null],
    'neither usable' => [['hosted_url' => null, 'url' => null], null],
]);

it('sends the billable seat count as the checkout quantity where the plan is per seat', function () {
    vpsLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/checkout-sessions' => Http::response(['data' => ['id' => 'cs-1', 'status' => 'open', 'url' => 'https://checkout.stripe.test/c/pay_1', 'hosted_url' => 'https://pay.test/r/tok-1', 'customer_id' => 'c1', 'subscription_id' => VPS_SUBSCRIPTION, 'subscription_state' => 'incomplete', 'quantity' => 4]], 201),
    ]);
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'], Api::key())->assertCreated();

    // Api::team(): owner, admin and two members take a seat; the guest is inside the allowance.
    Http::assertSent(fn (Request $r) => $r->url() === 'https://pay.test/v1/checkout-sessions' && $r['quantity'] === 4);
    // Not stored: only ventPay's read-back may say what the quantity is (an unconfirmed number would make the sync skip a real change).
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBeNull();
});

it('counts the checkout seats with the target plan\'s guest allowance, not the current entitlements\'', function () {
    vpsLive();
    config(['venttask.ventpay.seats.guests.team' => 0]); // spec 16 / ventPay catalogue: this plan allows no free guests
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/checkout-sessions' => Http::response(['data' => ['id' => 'cs-1', 'status' => 'open', 'url' => 'https://checkout.stripe.test/c/pay_1', 'customer_id' => 'c1', 'subscription_id' => VPS_SUBSCRIPTION, 'subscription_state' => 'incomplete']], 201),
    ]);
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'], Api::key())->assertCreated();
    Http::assertSent(fn (Request $r) => $r->url() === 'https://pay.test/v1/checkout-sessions' && $r['quantity'] === 5); // owner, admin, 2 members + the guest
});

it('sends no quantity for a plan that is not per seat', function () {
    vpsLive();
    config(['venttask.ventpay.seats.plans' => []]);
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/checkout-sessions' => Http::response(['data' => ['id' => 'cs-1', 'status' => 'open', 'url' => 'https://checkout.stripe.test/c/pay_1', 'customer_id' => 'c1', 'subscription_id' => VPS_SUBSCRIPTION, 'subscription_state' => 'incomplete']], 201),
    ]);
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'], Api::key())->assertCreated();
    Http::assertSent(fn (Request $r) => $r->url() === 'https://pay.test/v1/checkout-sessions' && ! array_key_exists('quantity', $r->data()));
    expect(app(BillingMirror::class)->find($this->ws['id'])['seats_quantity'])->toBeNull();
});

it('hands a page address to the browser only on an allowed origin: exact host, no userinfo, https', function (string $address) {
    vpsLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/checkout-sessions' => Http::response(['data' => ['id' => 'cs-1', 'status' => 'open', 'hosted_url' => $address, 'url' => 'https://checkout.stripe.test/c/ok', 'customer_id' => 'c1', 'subscription_id' => VPS_SUBSCRIPTION, 'subscription_state' => 'incomplete']], 201),
        'pay.test/v1/billing-portal-sessions' => Http::response(['data' => ['hosted_url' => $address, 'url' => 'https://billing.stripe.test/p/ok']], 201),
    ]);
    $this->postJson(Api::url($this->ws, 'billing/checkout'), ['plan' => 'team', 'currency' => 'EUR'], Api::key())->assertStatus(503)->assertJsonPath('code', 'billing_unreachable');
    $this->postJson(Api::url($this->ws, 'billing/portal'), [], Api::key())->assertStatus(503)->assertJsonPath('code', 'billing_unreachable');
})->with([
    'other host' => ['https://evil.test/r/tok'],
    'lookalike suffix' => ['https://pay.test.evil.test/r/tok'],
    'userinfo' => ['https://pay.test@evil.test/r/tok'],
    'other port' => ['https://pay.test:8443/r/tok'],
]);

it('refuses the provider url fallback too when it is off the allow-list, and accepts a host in any case', function () {
    vpsLive();
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 900]),
        'pay.test/v1/billing-portal-sessions' => Http::sequence()
            ->push(['data' => ['url' => 'https://evil.test/p/1']], 201)
            ->push(['data' => ['hosted_url' => 'https://PAY.test/r/tok']], 201),
    ]);
    $this->postJson(Api::url($this->ws, 'billing/portal'), [], Api::key())->assertStatus(503);
    $this->postJson(Api::url($this->ws, 'billing/portal'), [], Api::key())->assertCreated()->assertJsonPath('data.url', 'https://PAY.test/r/tok');
});
