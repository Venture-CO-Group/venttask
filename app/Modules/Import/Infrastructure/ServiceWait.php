<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\ImportRefused;
use Closure;

/**
 * What to do when a service says "wait": a queued job does; a web request must not — it would hold
 * one of the few PHP workers and its transaction for minutes — and answers 429 with Retry-After.
 */
final class ServiceWait
{
    /** @return Closure(int): void */
    public static function in(bool $console): Closure
    {
        return static function (int $seconds) use ($console): void {
            if (! $console) {
                throw ImportRefused::serviceBusy($seconds);
            }
            sleep($seconds);
        };
    }

    /** Seconds one call may take. */
    public static function timeout(bool $console): int
    {
        return $console ? 60 : 10;
    }
}
