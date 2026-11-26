<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use Closure;
use Illuminate\Database\ConnectionInterface;

final class DatabaseProcessedEvents implements ProcessedEvents
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function once(string $consumer, string $eventId, Closure $effect): void
    {
        $this->db->transaction(function () use ($consumer, $eventId, $effect): void {
            // The marker and the effect commit together; a concurrent duplicate waits on the key.
            $inserted = $this->db->table('processed_events')->insertOrIgnore([
                'consumer' => $consumer,
                'event_id' => $eventId,
                'processed_at' => now(),
            ]);

            if ($inserted === 1) {
                $effect();
            }
        });
    }
}
