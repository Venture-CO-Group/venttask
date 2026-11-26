<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * The one realtime message (ADR-0012): something changed — what (type, id), how (change), by whom.
 * Never the resource itself: each client reads it again through the API, which applies every
 * visibility rule. Sent to everyone listening except the browser tab that made the change.
 */
final class ResourceChanged implements ShouldBroadcast
{
    use InteractsWithSockets;

    /** Its own blocking-read queue: no polling pause before it goes out. */
    public string $connection;

    public string $queue = 'realtime';

    /** @param  list<string>  $channels  channel names without the "private-" prefix */
    public function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly string $change,
        public readonly string $actor,
        public readonly string $workspaceId,
        public readonly array $channels,
    ) {
        $this->connection = (string) config('venttask.realtime.queue_connection');
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(fn (string $name): PrivateChannel => new PrivateChannel($name), $this->channels);
    }

    public function broadcastAs(): string
    {
        return 'changed';
    }

    /** @return array{type: string, id: string, change: string, actor: string, workspace_id: string} */
    public function broadcastWith(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'change' => $this->change, 'actor' => $this->actor, 'workspace_id' => $this->workspaceId];
    }
}
