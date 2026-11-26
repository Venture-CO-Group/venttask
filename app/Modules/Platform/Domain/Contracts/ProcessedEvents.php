<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use Closure;

/** Makes an at-least-once consumer effectively-once: one effect per (consumer, event id). */
interface ProcessedEvents
{
    /** Runs $effect unless this consumer already processed the event; atomic with the effect. */
    public function once(string $consumer, string $eventId, Closure $effect): void;
}
