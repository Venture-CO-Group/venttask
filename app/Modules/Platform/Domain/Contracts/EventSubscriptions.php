<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use Closure;

/**
 * ADR-0021 (shared with the M7.8 automations): a durable subscriber of outbox events. The handler runs
 * once per (consumer, event id) — atomically with what it writes (ProcessedEvents) — only for events
 * delivered from the outbox (an event without an id is never handed over), and never for one an import
 * caused (rule 8). It runs outside any workspace scope: the handler opens its event's workspace.
 */
interface EventSubscriptions
{
    /**
     * @template T of OutboxEvent
     *
     * @param  list<class-string<T>>  $events
     * @param  Closure(T, string): void  $handler  the event and its outbox id
     */
    public function subscribe(string $consumer, array $events, Closure $handler): void;
}
