<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Delivers committed outbox rows to their listeners — at least once: a row is marked only after
 * its listeners returned, so a crash in between delivers it again (consumers deduplicate with
 * ProcessedEvents). Failures back off exponentially (max 1 h) and keep the error class; after
 * MAX_ATTEMPTS the row is parked. The drain runs without a workspace scope: a listener that writes
 * tenant data opens the scope of the workspace named in its event.
 */
final class DrainOutbox
{
    private const MAX_BACKOFF_SECONDS = 3600;

    /** After this many failures the row is parked (failed_at) for a human, not retried forever. */
    public const MAX_ATTEMPTS = 10;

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
                ->whereNull('failed_at')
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
                    // Messages can carry SQL bindings, URLs with credentials, personal data: the
                    // row keeps class and code only; the full exception goes to the log by id.
                    $this->db->table('outbox')->where('id', $row->id)->update([
                        'attempts' => $attempts,
                        'available_at' => now()->addSeconds(min(self::MAX_BACKOFF_SECONDS, 2 ** $attempts * 15)),
                        'last_error' => $e::class.' (code '.$e->getCode().')',
                        'failed_at' => $attempts >= self::MAX_ATTEMPTS ? now() : null,
                    ]);
                    Log::error('outbox_delivery_failed', [
                        'event' => 'outbox_delivery_failed',
                        'outbox_id' => (string) $row->id,
                        'attempts' => $attempts,
                        'parked' => $attempts >= self::MAX_ATTEMPTS,
                        'exception' => $e,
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
