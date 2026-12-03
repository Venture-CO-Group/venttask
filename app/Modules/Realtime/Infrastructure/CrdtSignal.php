<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * M7.10 (ADR-0024, ADR-0012): the thin CRDT signal on crdt.{ws}.{subject}.{id} — "there is
 * something new up to seq" (type crdt), "start again from the canonical text" (crdt.reset) or
 * "this person lost access" (crdt.revoked, M7.11, with their sub) or "who sees it changed: check"
 * (crdt.access, M7.11). Never
 * the update itself: each client pulls it through the API, which checks its rights every time.
 */
final class CrdtSignal implements ShouldBroadcast
{
    use InteractsWithSockets;

    public string $connection;

    public string $queue = 'realtime';

    /** Never before the row it announces is committed (a peer would pull nothing). */
    public bool $afterCommit = true;

    public function __construct(
        public readonly string $type,
        public readonly string $workspaceId,
        public readonly string $subject,
        public readonly string $id,
        public readonly int $seq,
        public readonly int $epoch,
        /** crdt.revoked only: whose access is gone (their client closes; the others drop them from presence). */
        public readonly ?string $sub = null,
    ) {
        $this->connection = (string) config('venttask.realtime.queue_connection');
    }

    public static function channelName(string $workspaceId, string $subject, string $id): string
    {
        return "crdt.{$workspaceId}.{$subject}.{$id}";
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(self::channelName($this->workspaceId, $this->subject, $this->id))];
    }

    public function broadcastAs(): string
    {
        return 'crdt';
    }

    /** @return array{type: string, subject: string, id: string, seq: int, epoch: int, sub?: string} */
    public function broadcastWith(): array
    {
        $body = ['type' => $this->type, 'subject' => $this->subject, 'id' => $this->id, 'seq' => $this->seq, 'epoch' => $this->epoch];

        return $this->sub === null ? $body : [...$body, 'sub' => $this->sub];
    }
}
