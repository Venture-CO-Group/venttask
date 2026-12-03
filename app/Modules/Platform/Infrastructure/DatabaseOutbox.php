<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Application\Support\EventCauses;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\OutboxEvent;
use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Platform\Domain\OutboxRequiresTransaction;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseOutbox implements Outbox
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Dispatcher $events,
    ) {}

    public function record(OutboxEvent $event): string
    {
        if ($this->db->transactionLevel() === 0) {
            throw new OutboxRequiresTransaction;
        }

        $id = (string) Str::ulid();
        $payload = $event->outboxPayload();
        // ADR-0022: what an automation run writes carries its cause chain (an import's own cause stays).
        $cause = EventCauses::current();
        if ($cause !== null && $cause->cause() !== null && ! isset($payload['cause'])) {
            $payload['cause'] = $cause->cause();
            $payload['cause_chain'] = $cause->chain;
        }
        if ($cause !== null && $cause->batch !== null && ! isset($payload['cause_batch'])) {
            $payload['cause_batch'] = $cause->batch; // one bulk action (ADR-0022: one event for a rule's rate)
        }
        $this->db->table('outbox')->insert([
            'id' => $id,
            'event' => $event::class,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'available_at' => now(),
            'attempts' => 0,
        ]);

        // Realtime cannot wait for the drain: tell in-process listeners once this commits (never on rollback).
        if ($this->db instanceof Connection) {
            $this->db->afterCommit(fn () => $this->events->dispatch(new OutboxRecorded($event)));
        }

        return $id;
    }
}
