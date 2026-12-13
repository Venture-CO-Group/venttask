<?php

declare(strict_types=1);

use App\Modules\Billing\Application\Jobs\RefreshEntitlementsJob;
use App\Modules\Billing\Domain\WebhookEventKey;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.1 (spec 17): POST /webhooks/ventpay — the v2 signature, one handling per X-VentPay-Event-Id, only
 * our own customer_ref, and the payload only as a trigger: a queued read-back, nothing stored from it.
 */
const VPW_SUB = '0f4b5c6d-1a2b-4c3d-8e9f-a0b1c2d3e4f5';

/** A made-up key of the right shape (64 hex characters), derived here rather than written out. */
function vpwSecret(): string
{
    return hash('sha256', 'venttask-test: ventpay webhook key');
}

/** @param  array<string, mixed>  $payload */
function vpwSend(object $test, string $type, array $payload, ?string $eventId = null, ?string $secret = null, ?string $signature = null): TestResponse
{
    $secret ??= vpwSecret();
    $eventId ??= (string) Str::uuid();
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $t = (string) now()->getTimestamp();
    $signature ??= "t={$t},v2=".hash_hmac('sha256', $t."\n".$eventId."\n".$type."\n".$body, (string) $secret);

    return $test->call('POST', '/webhooks/ventpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_VENTPAY_EVENT_ID' => $eventId,
        'HTTP_X_VENTPAY_EVENT' => $type,
        'HTTP_X_VENTPAY_SIGNATURE_V2' => $signature,
        'HTTP_X_VENTPAY_DELIVERY' => 'd-1',
        'HTTP_X_VENTPAY_ATTEMPT' => '1',
    ], $body);
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    config(['venttask.ventpay.webhook_secret' => vpwSecret()]);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->ref = 'venttask:ws_'.$this->ws['id'];
});

it('does not exist without a configured secret', function () {
    config(['venttask.ventpay.webhook_secret' => '']);
    vpwSend($this, 'entitlement.changed', ['customer_ref' => $this->ref], secret: 'anything')->assertNotFound();
    Queue::assertNothingPushed();
});

it('answers 401 to a bad, old or v1-only signature and queues nothing', function () {
    vpwSend($this, 'entitlement.changed', ['customer_ref' => $this->ref], secret: strrev(vpwSecret()))->assertUnauthorized();
    $old = (string) (now()->getTimestamp() - 301);
    vpwSend($this, 'entitlement.changed', ['customer_ref' => $this->ref], signature: "t={$old},v2=".str_repeat('a', 64))->assertUnauthorized();
    vpwSend($this, 'entitlement.changed', ['customer_ref' => $this->ref], signature: 't='.now()->getTimestamp().',v1='.str_repeat('a', 64))->assertUnauthorized();
    Queue::assertNothingPushed();
});

it('queues one read-back for a signed entitlement.changed about one of ours, once per event id', function () {
    $id = (string) Str::uuid();
    // The payload claims things; none of it is used — only who it is about.
    vpwSend($this, 'entitlement.changed', ['customer_id' => 'c1', 'plan' => 'business', 'access' => 'full', 'customer_ref' => $this->ref], $id)->assertNoContent();
    vpwSend($this, 'entitlement.changed', ['customer_id' => 'c1', 'plan' => 'business', 'access' => 'full', 'customer_ref' => $this->ref], $id)->assertNoContent();

    Queue::assertPushed(RefreshEntitlementsJob::class, 1);
    Queue::assertPushed(RefreshEntitlementsJob::class, fn (RefreshEntitlementsJob $job) => $job->workspaceId === $this->ws['id'] && $job->subscriptionHint === null);
    // The dedupe is the event id's marker, not the job's uniqueness: one row for the repeated id ...
    $marked = fn (): array => DB::table('processed_events')->where('consumer', 'ventpay-webhook')->orderBy('event_id')->pluck('event_id')->all();
    expect($marked())->toBe([WebhookEventKey::of($id)]);

    // ... and a second, different event about the same workspace is a new delivery with its own marker.
    $other = (string) Str::uuid();
    vpwSend($this, 'entitlement.changed', ['customer_ref' => $this->ref], $other)->assertNoContent();
    expect($marked())->toEqualCanonicalizing([WebhookEventKey::of($id), WebhookEventKey::of($other)]);
});

it('lets a new event queue a fresh read-back once the queued one has started (unique until processing)', function () {
    // A change that lands while a read-back is already running must not be swallowed by its lock.
    expect(new RefreshEntitlementsJob($this->ws['id']))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('passes a subscription event\'s subscription id on as a hint to read back', function () {
    vpwSend($this, 'subscription.changed', ['subscription_id' => VPW_SUB, 'customer_ref' => $this->ref, 'to' => 'active'])->assertNoContent();
    Queue::assertPushed(RefreshEntitlementsJob::class, fn (RefreshEntitlementsJob $job) => $job->subscriptionHint === VPW_SUB);
});

it('acknowledges and ignores another app\'s reference, a forgotten or missing one, and other event types', function (string $type, array $payload) {
    vpwSend($this, $type, $payload)->assertNoContent();
    Queue::assertNothingPushed();
})->with([
    'another app' => ['entitlement.changed', ['customer_ref' => 'ventcookie:tenant_42']],
    'a longer prefix' => ['entitlement.changed', ['customer_ref' => 'venttask2:ws_01JTESTAAAAAAAAAAAAAAAAAAA']],
    'forgotten' => ['subscription.canceled', ['customer_ref' => '[forgotten]']],
    'null' => ['entitlement.changed', ['customer_ref' => null]],
    'missing' => ['entitlement.changed', ['customer_id' => 'c1']],
    'not a string' => ['entitlement.changed', ['customer_ref' => ['venttask:ws_01JTESTAAAAAAAAAAAAAAAAAAA']]],
    'payment' => ['payment.succeeded', ['customer_id' => 'c1']],
    'probe' => ['webhook.test', ['probe' => true]],
]);

it('refuses a signed delivery whose event id is not a UUID', function () {
    vpwSend($this, 'entitlement.changed', ['customer_ref' => $this->ref], 'not-a-uuid')->assertStatus(422);
    Queue::assertNothingPushed();
});
