<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Support;

use App\Modules\Platform\Domain\EventCause;
use Closure;

/**
 * ADR-0022: the cause the outbox stamps on every event recorded while $work runs (an automation run
 * writes through the ordinary Actions, which know nothing of rules). Static: every class resolves its
 * own instance; nesting restores the outer cause.
 */
final class EventCauses
{
    private static ?EventCause $current = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function within(EventCause $cause, Closure $work): mixed
    {
        $outer = self::$current;
        self::$current = $cause;
        try {
            return $work();
        } finally {
            self::$current = $outer;
        }
    }

    public static function current(): ?EventCause
    {
        return self::$current;
    }
}
