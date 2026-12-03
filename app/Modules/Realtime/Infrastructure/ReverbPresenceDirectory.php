<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure;

use App\Modules\Realtime\Domain\Contracts\PresenceDirectory;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\Facades\Log;
use Throwable;

/** M7.11: Reverb's `GET /apps/{id}/channels/presence-…/users`; null without a Pusher-compatible broadcaster. */
final class ReverbPresenceDirectory implements PresenceDirectory
{
    public function __construct(private readonly Factory $broadcast) {}

    public function members(string $channel): ?array
    {
        try {
            $driver = $this->broadcast->connection();
            if (! $driver instanceof PusherBroadcaster) {
                return null;
            }
            $users = $driver->getPusher()->getPresenceUsers('presence-'.$channel)->users ?? [];

            return array_values(array_map(fn (object $user): string => (string) ($user->id ?? ''), (array) $users));
        } catch (Throwable $e) {
            Log::warning('crdt_presence_unknown', ['event' => 'crdt_presence_unknown', 'exception' => $e::class]);

            return null;
        }
    }
}
