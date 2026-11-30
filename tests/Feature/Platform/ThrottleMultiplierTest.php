<?php

declare(strict_types=1);

use App\Modules\Platform\Http\Middleware\ThrottleRequests;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

// Local e2e only: Playwright drives one account through hundreds of requests a minute, so the dev
// stack may raise the literal `throttle:N,M` limits by a multiplier. Anywhere else the literal
// limit holds — whatever the configuration says.

beforeEach(function () {
    Route::middleware('throttle:2,1,throttle-multiplier-test')->get('/__throttle-multiplier-test', fn () => 'ok');
});

function hitThrottledRoute(int $times): int
{
    $status = 0;
    for ($i = 0; $i < $times; $i++) {
        $status = test()->get('/__throttle-multiplier-test')->getStatusCode();
    }

    return $status;
}

it('registers the project throttle over the framework alias', function () {
    expect(app(Kernel::class)->getMiddlewareAliases()['throttle'])->toBe(ThrottleRequests::class);
});

it('raises the literal limit by the multiplier in the local environment', function () {
    app()->detectEnvironment(fn () => 'local');
    config(['venttask.throttle_multiplier' => 10]);

    expect(hitThrottledRoute(20))->toBe(200)
        ->and(hitThrottledRoute(1))->toBe(429);
});

it('ignores the multiplier in production', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['venttask.throttle_multiplier' => 10]);

    expect(hitThrottledRoute(2))->toBe(200)
        ->and(hitThrottledRoute(1))->toBe(429);
});

it('ignores the multiplier in the test environment', function () {
    config(['venttask.throttle_multiplier' => 10]);

    expect(app()->environment())->toBe('testing')
        ->and(hitThrottledRoute(2))->toBe(200)
        ->and(hitThrottledRoute(1))->toBe(429);
});

it('leaves named limiters to their own definition', function () {
    app()->detectEnvironment(fn () => 'local');
    config(['venttask.throttle_multiplier' => 10]);
    RateLimiter::for('throttle-multiplier-named', fn () => Limit::perMinute(1)->by('named'));
    Route::middleware('throttle:throttle-multiplier-named')->get('/__throttle-multiplier-named', fn () => 'ok');

    expect($this->get('/__throttle-multiplier-named')->getStatusCode())->toBe(200)
        ->and($this->get('/__throttle-multiplier-named')->getStatusCode())->toBe(429);
});

it('never lowers the limit below the literal one', function () {
    app()->detectEnvironment(fn () => 'local');
    config(['venttask.throttle_multiplier' => 0]);

    expect(hitThrottledRoute(2))->toBe(200)
        ->and(hitThrottledRoute(1))->toBe(429);
});
