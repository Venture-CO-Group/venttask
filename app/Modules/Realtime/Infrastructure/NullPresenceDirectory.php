<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure;

use App\Modules\Realtime\Domain\Contracts\PresenceDirectory;

/** M7.11: presence not known (tests, no Reverb): a revoke then names nobody. */
final class NullPresenceDirectory implements PresenceDirectory
{
    /** @var array<string, list<string>> tests: who is on which presence channel */
    public array $present = [];

    public function members(string $channel): ?array
    {
        return $this->present[$channel] ?? null;
    }
}
