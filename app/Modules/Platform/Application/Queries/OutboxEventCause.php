<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Queries;

use App\Modules\Platform\Domain\EventCause;
use Illuminate\Database\ConnectionInterface;

/**
 * ADR-0022: the cause chain an outbox event was recorded with (empty: a person's own change, or an
 * unknown id). The outbox carries no tenant data (platform table).
 */
final class OutboxEventCause
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function of(string $eventId): EventCause
    {
        $payload = $this->db->table('outbox')->where('id', $eventId)->value('payload');
        $data = is_string($payload) ? json_decode($payload, true) : null;

        return EventCause::fromPayload(is_array($data) ? $data : []);
    }
}
