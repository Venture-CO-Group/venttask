<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests as FrameworkThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `throttle` alias. Identical to the framework's, except that in the LOCAL environment the literal
 * `throttle:N,M` limits are multiplied by `venttask.throttle_multiplier` (env VENTTASK_THROTTLE_MULTIPLIER,
 * set by docker-compose.yml for the dev stack), so the Playwright suite — one account, hundreds of
 * requests a minute — does not run into 429. Production, staging and the test suite always use the
 * literal limits; named limiters (`throttle:search`) are never touched.
 */
final class ThrottleRequests extends FrameworkThrottleRequests
{
    /**
     * @param  int|string  $maxAttempts
     * @param  float|int  $decayMinutes
     * @param  string  $prefix
     */
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = ''): Response
    {
        // The framework tells a named limiter (`throttle:search`) by its argument count: keep it.
        $arguments = func_get_args();
        $arguments[2] = self::effectiveLimit($maxAttempts);

        return parent::handle(...$arguments);
    }

    public static function effectiveLimit(int|string $maxAttempts): int|string
    {
        if (! is_numeric($maxAttempts) || ! app()->environment('local')) {
            return $maxAttempts;
        }

        $multiplier = max(1, (int) config('venttask.throttle_multiplier', 1));

        return (int) $maxAttempts * $multiplier;
    }
}
