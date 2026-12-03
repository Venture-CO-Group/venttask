<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Scout\EngineManager;

it('runs Inertia on the web middleware group', function () {
    /** @var Illuminate\Foundation\Http\Kernel $kernel */
    $kernel = app(Kernel::class);

    expect($kernel->getMiddlewareGroups()['web'])->toContain(HandleInertiaRequests::class);
});

it('keeps the Horizon dashboard closed to everyone until ventSSO roles exist', function () {
    expect(Gate::forUser(null)->allows('viewHorizon'))->toBeFalse();
});

it('answers 403 on the Horizon dashboard outside local', function () {
    expect(app()->environment('local'))->toBeFalse();

    $this->get('/horizon')->assertForbidden();
    $this->get('/horizon/api/stats')->assertForbidden();
});

it('keeps Horizon closed even when APP_ENV is local', function () {
    app()->detectEnvironment(fn () => 'local');

    $this->get('/horizon')->assertForbidden();
});

it('defines the queues of spec section 19 in Horizon, plus realtime (ADR-0012)', function () {
    $queues = collect(config('horizon.defaults'))->pluck('queue')->flatten()->all();

    // M7.7 (ADR-0021): outgoing webhooks on their own queue; M7.8 (ADR-0022): automation runs on theirs.
    expect($queues)->toEqualCanonicalizing(['notify', 'default', 'files', 'search', 'maintenance', 'import', 'realtime', 'webhooks', 'automations']);
});

it('publishes reverb, broadcasting and scout configuration', function () {
    expect(config('reverb.servers.reverb'))->toBeArray()
        ->and(config('broadcasting.connections.reverb.driver'))->toBe('reverb')
        ->and(config('scout.meilisearch.host'))->toBeString()
        ->and(app(EngineManager::class)->getDefaultDriver())->toBe('null');
});

it('runs the test suite against the test database, whatever the container environment says', function () {
    expect(config('database.default'))->toBe('pgsql')
        ->and(config('database.connections.pgsql.database'))->toBe('venttask_test')
        ->and(config('mail.default'))->toBe('array');
});

it('keeps the Inertia DevTools recorder off unless switched on explicitly (M5.6 security S5)', function () {
    expect(config('inertia.devtools.enabled'))->toBeFalse()
        ->and(config('inertia.devtools.storage.path'))->toBeString(); // the rest of the package's settings stay
});

it('sends outgoing webhooks from the dedicated container only (HORIZON_ROLE, fail closed)', function () {
    // The plan Horizon really provisions: it merges every `defaults` supervisor into the environment's plan.
    $supervisors = function (?string $role): array {
        $previousEnv = getenv('APP_ENV');
        $_ENV['HORIZON_ROLE'] = $_SERVER['HORIZON_ROLE'] = $role ?? '';
        putenv('HORIZON_ROLE'.($role === null ? '' : '='.$role));
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
        putenv('APP_ENV=production');

        try {
            $config = require base_path('config/horizon.php');

            return array_keys((new ProvisioningPlan('test', $config['environments'], $config['defaults']))->plan['production']);
        } finally {
            unset($_ENV['HORIZON_ROLE'], $_SERVER['HORIZON_ROLE']);
            putenv('HORIZON_ROLE');
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = (string) $previousEnv;
            putenv('APP_ENV='.$previousEnv);
        }
    };

    expect($supervisors('webhooks'))->toBe(['webhooks'])
        // M7.8 (ADR-0022): automation runs belong to the app container (no egress), never the webhooks one.
        ->and($supervisors(null))->toEqualCanonicalizing(['app', 'import', 'realtime', 'automations'])
        ->and($supervisors('anything-else'))->not->toContain('webhooks');
});
