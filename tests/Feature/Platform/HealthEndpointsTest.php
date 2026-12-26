<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\DependencyProbe;
use App\Modules\Platform\Infrastructure\Health\LiveDependencyProbe;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const OPS_TOKEN = 'test-ops-token-0123456789abcdef0123456789';

beforeEach(function () {
    config(['venttask.ops.integrations_token' => OPS_TOKEN]);
    Cache::flush();
});

/*
 * The unified Venture health format (application/health+json, read by ventHub):
 *   GET /up     — cheap liveness for deploy.sh and the container healthcheck: no dependency checks
 *   GET /health — per-dependency document, ~10 s cache, 503 only on fail, no token, no session
 */
function fakeDependencies(bool $database = true, bool $redis = true, ?bool $search = null, ?bool $queue = null): void
{
    app()->instance(DependencyProbe::class, new class($database, $redis, $search, $queue) implements DependencyProbe
    {
        public function __construct(private bool $db, private bool $redis, private ?bool $search, private ?bool $queue) {}

        public function database(): bool
        {
            return $this->db;
        }

        public function redis(): bool
        {
            return $this->redis;
        }

        public function search(): ?bool
        {
            return $this->search;
        }

        public function queue(): ?bool
        {
            return $this->queue;
        }
    });
}

it('answers /up with 200 and a health+json pass, touching no dependency and setting no cookie', function () {
    fakeDependencies(database: false, redis: false);
    DB::enableQueryLog();

    $response = $this->get('/up')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json')
        ->and($response->json())->toBe(['status' => 'pass'])
        ->and($response->headers->getCookies())->toBe([])
        ->and(DB::getQueryLog())->toBe([]);
});

it('answers /health in the unified format, without a token or a session cookie', function () {
    fakeDependencies();
    config(['app.version' => 'sha-abc1234']);

    $response = $this->get('/health')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json')
        ->and($response->json())->toBe([
            'status' => 'pass',
            'version' => 'sha-abc1234',
            'checks' => [
                'database' => [['status' => 'pass', 'componentType' => 'datastore']],
                'redis' => [['status' => 'pass', 'componentType' => 'datastore']],
            ],
        ])
        ->and($response->headers->getCookies())->toBe([]);
});

it('reports a null version when no release tag is set', function () {
    fakeDependencies();
    config(['app.version' => null]);

    $this->get('/health')->assertOk()->assertJsonPath('version', null);
});

it('fails /health with 503 when the database or redis is down', function (bool $database, bool $redis, string $failing) {
    fakeDependencies(database: $database, redis: $redis);

    $response = $this->get('/health')->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath("checks.{$failing}.0.status", 'fail');

    expect($response->headers->get('Content-Type'))->toStartWith('application/health+json');
})->with([
    'database' => [false, true, 'database'],
    'redis' => [true, false, 'redis'],
]);

it('warns (200) when search or the queue workers are down', function () {
    fakeDependencies(search: false, queue: false);

    $this->get('/health')->assertOk()
        ->assertJsonPath('status', 'warn')
        ->assertJsonPath('checks.search', [['status' => 'warn', 'componentType' => 'datastore']])
        ->assertJsonPath('checks.queue', [['status' => 'warn', 'componentType' => 'component']]);
});

it('caches the /health result for about ten seconds', function () {
    fakeDependencies();
    $this->get('/health')->assertOk();

    fakeDependencies(database: false);
    $this->get('/health')->assertOk();

    $this->travel(11)->seconds();
    $this->get('/health')->assertStatus(503);
});

it('never leaks error details or hosts from /health', function () {
    fakeDependencies(database: false, redis: false, search: false, queue: false);
    config(['scout.meilisearch.host' => 'http://meili-internal-42:7700']);

    $body = (string) $this->get('/health')->getContent();

    expect($body)->not->toContain('Exception')
        ->and($body)->not->toContain('meili-internal-42')
        ->and($body)->not->toContain((string) config('database.connections.pgsql.host'));
});

it('rate-limits /health', function () {
    $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'health');

    expect($route)->not->toBeNull()
        ->and(collect($route->gatherMiddleware())->contains(fn ($m) => str_starts_with((string) $m, 'throttle:')))->toBeTrue();
});

it('probes the real database and redis, and leaves search and queue out when they are not wired', function () {
    config(['scout.driver' => 'collection', 'queue.default' => 'sync']);

    $probe = app(LiveDependencyProbe::class);

    expect($probe->database())->toBeTrue()
        ->and($probe->redis())->toBeTrue()
        ->and($probe->search())->toBeNull()
        ->and($probe->queue())->toBeNull();
});

it('reports search as down when Meilisearch does not answer', function () {
    config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://meili.test']);
    Http::fake(['meili.test/*' => Http::response(['status' => 'unavailable'], 503)]);

    expect(app(LiveDependencyProbe::class)->search())->toBeFalse();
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
