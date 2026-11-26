<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure\Channels;

use Illuminate\Contracts\Auth\Authenticatable;

/** user.{sub}: one's own personal channel (My Day, assignments) — nobody else's. */
final class UserChannel
{
    public function join(Authenticatable $user, string $sub): bool
    {
        return hash_equals((string) $user->getAuthIdentifier(), $sub);
    }
}
