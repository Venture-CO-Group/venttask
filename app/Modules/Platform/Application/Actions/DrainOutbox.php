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
        $delivered = 0;

        // One short transaction per row: claim (skip rows another worker holds), deliver, mark.
        // A failure — even one that aborts the database transaction — touches only its own row.
        for ($i = 0; $i < $limit; $i++) {
            $outcome = $this->deliverNext();
            if ($outcome === null) {
                break;
            }
            $delivered += $outcome ? 1 : 0;
        }

        return $delivered;
    }

    /** @return bool|null true delivered, false failed, null nothing left */
    private function deliverNext(): ?bool
    {
        $failed = null;

        try {
            $id = $this->db->transaction(function (): ?string {
                $row = $this->db->table('outbox')
                    ->whereNull('dispatched_at')
                    ->whereNull('failed_at')
                    ->where('available_at', '<=', now())
                    ->orderBy('id')
                    ->limit(1)
                    ->lock('for update skip locked')
                    ->first();

                if ($row === null) {
                    return null;
                }

                $this->deliver((string) $row->id, (string) $row->event, (string) $row->payload);
                $this->db->table('outbox')->where('id', $row->id)->update(['dispatched_at' => now(), 'last_error' => null]);

                return (string) $row->id;
            });
        } catch (OutboxDeliveryFailed $e) {
            $failed = $e;
            $id = $e->outboxId;
        }

        if ($failed === null) {
            return $id === null ? null : true;
        }

        // The delivery's transaction is rolled back; record the failure in a fresh one.
        $this->db->transaction(function () use ($failed): void {
            $attempts = (int) $this->db->table('outbox')->where('id', $failed->outboxId)->value('attempts') + 1;
            $cause = $failed->getPrevious() ?? $failed;
            // Messages can carry SQL bindings, URLs with credentials, personal data: the row keeps
            // class and code only; the full exception goes to the log by id.
            $this->db->table('outbox')->where('id', $failed->outboxId)->update([
                'attempts' => $attempts,
                'available_at' => now()->addSeconds(min(self::MAX_BACKOFF_SECONDS, 2 ** $attempts * 15)),
                'last_error' => $cause::class.' (code '.$cause->getCode().')',
                'failed_at' => $attempts >= self::MAX_ATTEMPTS ? now() : null,
            ]);
            Log::error('outbox_delivery_failed', [
                'event' => 'outbox_delivery_failed',
                'outbox_id' => $failed->outboxId,
                'attempts' => $attempts,
                'parked' => $attempts >= self::MAX_ATTEMPTS,
                'exception' => $cause,
            ]);
        });

        return false;
    }

    private function deliver(string $id, string $class, string $payload): void
    {
        try {
            // Never instantiate an arbitrary class named in a database row.
            if (! is_subclass_of($class, OutboxEvent::class)) {
                throw new RuntimeException("{$class} is not an OutboxEvent.");
            }

            /** @var array<string, mixed> $data */
            $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $this->events->dispatch($class::fromOutbox($id, $data));
        } catch (Throwable $e) {
            throw new OutboxDeliveryFailed($id, $e);
        }
    }
}
