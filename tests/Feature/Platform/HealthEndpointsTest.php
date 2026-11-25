<?php

declare(strict_types=1);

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

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer guess'])->assertTooManyRequests();
});

it('reports every integration as null-driven and unknown, not as an error', function () {
    $response = $this->getJson('/up/integrations', ['Authorization' => 'Bearer '.OPS_TOKEN]);

    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $integrations = $response->json('integrations');
    expect(array_keys($integrations))->toEqualCanonicalizing(['ventsso', 'ventmail', 'ventpay', 'ventsec', 'wasabi']);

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
        ->and($integrations['wasabi'])->toMatchArray(['module' => 'Files', 'driver' => 'fake', 'live_flag' => null]);
});

it('reports a module as live when its driver is live', function () {
    config(['venttask.drivers.mailer' => 'ventmail', 'venttask.live_flags.ventmail' => true]);

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer '.OPS_TOKEN])
        ->assertOk()
        ->assertJsonPath('integrations.ventmail.mode', 'live')
        ->assertJsonPath('integrations.ventmail.live_flag', true)
        ->assertJsonPath('integrations.ventmail.status', 'unknown');
});
