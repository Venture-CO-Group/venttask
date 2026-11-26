<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/** A domain event that travels through the transactional outbox. */
interface OutboxEvent
{
    /** @return array<string, mixed> JSON-serialisable, enough to rebuild the event */
    public function outboxPayload(): array;

    /**
     * @param  string  $eventId  the outbox row id — consumers deduplicate on it
     * @param  array<string, mixed>  $payload
     */
    public static function fromOutbox(string $eventId, array $payload): static;
}
