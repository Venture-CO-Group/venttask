<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\EventSubscriptions;
use App\Modules\Platform\Domain\Contracts\OutboxEvent;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;

/** EventSubscriptions over the outbox drain's dispatches (DrainOutbox → the event dispatcher). */
final class OutboxEventSubscriptions implements EventSubscriptions
{
    public function __construct(
        private readonly Dispatcher $events,
        private readonly ProcessedEvents $processed,
    ) {}

    public function subscribe(string $consumer, array $events, Closure $handler): void
    {
        foreach ($events as $class) {
            $this->events->listen($class, function (OutboxEvent $event) use ($consumer, $handler): void {
                $id = property_exists($event, 'eventId') && is_string($event->eventId) ? $event->eventId : '';
                if ($id === '') {
                    return; // not from the outbox: no id to deduplicate on
                }
                if ($event instanceof CausedEvent && $event->cause() === CausedEvent::IMPORT) {
                    return; // rule 8
                }
                $this->processed->once($consumer, $id, fn () => $handler($event, $id));
            });
        }
    }
}
