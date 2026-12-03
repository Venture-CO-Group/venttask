<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * When an outbox event was recorded (ISO 8601, UTC) — the moment the change happened, for consumers
 * that pass it on (a webhook's created_at, ADR-0021). Null for an unknown id. The outbox carries no
 * tenant data (platform table).
 */
final class OutboxEventTime
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function of(string $eventId): ?string
    {
        $at = $this->db->table('outbox')->where('id', $eventId)->value('created_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at)->utc()->toIso8601ZuluString();
    }
}
