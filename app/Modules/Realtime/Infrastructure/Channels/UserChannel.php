<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure\Channels;

use Illuminate\Contracts\Auth\Authenticatable;

/** user.{sub}: one's own personal channel (My Day, assignments) — nobody else's, and private only. */
final class UserChannel
{
    public function join(Authenticatable $user, string $sub): bool
    {
        // A presence channel would hand out who listens; there is nothing to share here.
        if (str_starts_with((string) request()->input('channel_name'), 'presence-')) {
            return false;
        }

        return hash_equals((string) $user->getAuthIdentifier(), $sub);
    }
}
