<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * Server-side idempotency keys (notification, payment writes …) are derived from what the
 * write is about — never random, so a retry produces the same key (M0.6 TILOS).
 */
final class IdempotencyKey
{
    public static function for(string $purpose, string ...$parts): string
    {
        return $purpose.':'.hash('sha256', implode("\x1F", [$purpose, ...$parts]));
    }
}
