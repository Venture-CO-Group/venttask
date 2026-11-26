<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\OutboxEvent;
use App\Modules\Platform\Domain\OutboxRequiresTransaction;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseOutbox implements Outbox
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function record(OutboxEvent $event): string
    {
        if ($this->db->transactionLevel() === 0) {
            throw new OutboxRequiresTransaction;
        }

        $id = (string) Str::ulid();
        $this->db->table('outbox')->insert([
            'id' => $id,
            'event' => $event::class,
            'payload' => json_encode($event->outboxPayload(), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'available_at' => now(),
            'attempts' => 0,
        ]);

        return $id;
    }
}
