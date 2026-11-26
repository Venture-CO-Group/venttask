<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use Throwable;

/**
 * Delivers committed outbox rows to their listeners — at least once: a row is marked only after
 * its listeners returned, so a crash in between delivers it again (consumers deduplicate with
 * ProcessedEvents). Failures back off exponentially (max 1 h) and keep the last error.
 */
final class DrainOutbox
{
    private const MAX_BACKOFF_SECONDS = 3600;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Dispatcher $events,
    ) {}

    /** @return int delivered rows */
    public function handle(int $limit = 100): int
    {
        return $this->db->transaction(function () use ($limit): int {
            $rows = $this->db->table('outbox')
                ->whereNull('dispatched_at')
                ->where('available_at', '<=', now())
                ->orderBy('id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get();

            $delivered = 0;
            foreach ($rows as $row) {
                try {
                    $this->deliver((string) $row->id, (string) $row->event, (string) $row->payload);
                    $this->db->table('outbox')->where('id', $row->id)->update(['dispatched_at' => now(), 'last_error' => null]);
                    $delivered++;
                } catch (Throwable $e) {
                    $attempts = (int) $row->attempts + 1;
                    $this->db->table('outbox')->where('id', $row->id)->update([
                        'attempts' => $attempts,
                        'available_at' => now()->addSeconds(min(self::MAX_BACKOFF_SECONDS, 2 ** $attempts * 15)),
                        'last_error' => mb_substr($e::class.': '.$e->getMessage(), 0, 2000),
                    ]);
                }
            }

            return $delivered;
        });
    }

    private function deliver(string $id, string $class, string $payload): void
    {
        // Never instantiate an arbitrary class named in a database row.
        if (! is_subclass_of($class, OutboxEvent::class)) {
            throw new RuntimeException("{$class} is not an OutboxEvent.");
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        // Each delivery in its own savepoint: a failing listener cannot poison the batch.
        $this->db->transaction(fn () => $this->events->dispatch($class::fromOutbox($id, $data)));
    }
}
