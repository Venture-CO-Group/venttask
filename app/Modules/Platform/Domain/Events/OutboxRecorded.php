<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * Fired in-process once the transaction that recorded $event committed — for consumers that must
 * react within a second (realtime), where the outbox drain (every minute) is too slow. Not durable:
 * a crash between commit and this event loses it; durable consumers stay on the outbox.
 */
final readonly class OutboxRecorded
{
    public function __construct(public OutboxEvent $event) {}
}
