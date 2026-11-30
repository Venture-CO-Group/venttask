<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

const OPS_TOKEN = 'test-ops-token-0123456789abcdef0123456789';

beforeEach(function () {
    config(['venttask.ops.integrations_token' => OPS_TOKEN]);
});

it('answers /up with 200', function () {
    $this->get('/up')->assertOk();
});

it('refuses /up/integrations without a token', function () {
    $this->getJson('/up/integrations')
        ->assertUnauthorized()
        ->assertJsonStructure(['message', 'errors', 'code'])
        ->assertJsonPath('code', 'unauthenticated');
});

it('refuses /up/integrations with a wrong token', function () {
    $this->getJson('/up/integrations', ['Authorization' => 'Bearer nope'])->assertUnauthorized();
});

it('refuses every request when no ops token is configured', function () {
    config(['venttask.ops.integrations_token' => null]);

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer '])->assertUnauthorized();
});

it('refuses every request when the ops token is an empty string, as in .env.example', function () {
    config(['venttask.ops.integrations_token' => '']);

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer '])->assertUnauthorized();
    $this->getJson('/up/integrations', ['Authorization' => 'Bearer ,'])->assertUnauthorized();
    $this->getJson('/up/integrations')->assertUnauthorized();
});

it('stays locked when the configured token is shorter than 32 characters', function () {
    config(['venttask.ops.integrations_token' => 'changeme']);

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer changeme'])->assertUnauthorized();
});

it('rate-limits token guessing', function () {
    foreach (range(1, 30) as $_) {
        $this->getJson('/up/integrations', ['Authorization' => 'Bearer guess']);
    }

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer guess'])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertExactJson(['message' => 'Too Many Attempts.', 'errors' => [], 'code' => 'too_many_requests']);
});

it('answers 429 in the project error format even without an Accept: application/json header', function () {
    foreach (range(1, 30) as $_) {
        $this->get('/up/integrations', ['Authorization' => 'Bearer guess']);
    }

    $this->get('/up/integrations', ['Authorization' => 'Bearer guess'])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'too_many_requests');
});

it('logs a rejected ops token with the reason and never the token itself', function () {
    Log::spy();

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer nope-secret-guess']);
    $this->getJson('/up/integrations');

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context): bool => $message === 'ops_token_rejected'
            && $context['event'] === 'ops_token_rejected'
            && $context['reason'] === 'invalid'
            && $context['route'] === 'platform.up.integrations'
            && ! str_contains((string) json_encode($context), 'nope-secret-guess')
            && ! array_key_exists('ip', $context)
    )->once();
    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context): bool => $message === 'ops_token_rejected' && $context['reason'] === 'missing'
    )->once();
});

it('never writes the presented token anywhere in the log, at any level', function () {
    $records = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$records): void {
        $records[] = $e->message.' '.json_encode($e->context);
    });

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer nope-secret-guess']);
    $this->getJson('/up/integrations', ['Authorization' => 'Bearer '.OPS_TOKEN]);

    expect($records)->not->toBeEmpty();
    foreach ($records as $record) {
        expect($record)->not->toContain('nope-secret-guess')->not->toContain(OPS_TOKEN);
    }
});

it('logs a locked endpoint as not_configured', function () {
    config(['venttask.ops.integrations_token' => '']);
    Log::spy();

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer whatever']);

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context): bool => $context['reason'] === 'not_configured'
    )->once();
});

it('does not log an accepted ops token', function () {
    Log::spy();

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer '.OPS_TOKEN])->assertOk();

    Log::shouldNotHaveReceived('warning');
});

it('reports every integration as null-driven and unknown, not as an error', function () {
    $response = $this->getJson('/up/integrations', ['Authorization' => 'Bearer '.OPS_TOKEN]);

    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $integrations = $response->json('integrations');
    expect(array_keys($integrations))->toEqualCanonicalizing(['ventsso', 'ventmail', 'ventpay', 'ventsec', 'wasabi', 'google_drive']);

    foreach ($integrations as $name => $integration) {
        expect($integration)
            ->toHaveKeys(['module', 'driver', 'live_flag', 'mode', 'status'])
            ->and($integration['mode'])->toBe('null', "{$name} mode")
            ->and($integration['status'])->toBe('unknown', "{$name} status");
    }

    expect($integrations['ventsso'])->toMatchArray(['module' => 'Accounts', 'driver' => 'fake', 'live_flag' => false])
        ->and($integrations['ventmail'])->toMatchArray(['module' => 'Notifications', 'driver' => 'null'])
        ->and($integrations['ventpay'])->toMatchArray(['module' => 'Billing', 'driver' => 'null'])
        ->and($integrations['ventsec'])->toMatchArray(['module' => 'Files', 'driver' => 'null'])
        ->and($integrations['wasabi'])->toMatchArray(['module' => 'Files', 'driver' => 'fake', 'live_flag' => null])
        ->and($integrations['google_drive'])->toMatchArray(['module' => 'Files', 'driver' => 'null', 'live_flag' => false, 'mode' => 'null']);
});

it('reports a module as live when its driver is live', function () {
    config(['venttask.drivers.mailer' => 'ventmail', 'venttask.live_flags.ventmail' => true]);

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer '.OPS_TOKEN])
        ->assertOk()
        ->assertJsonPath('integrations.ventmail.mode', 'live')
        ->assertJsonPath('integrations.ventmail.live_flag', true)
        ->assertJsonPath('integrations.ventmail.status', 'unknown');
});
