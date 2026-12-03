<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Domain\Contracts;

/**
 * M7.11: who is on a presence channel right now (Reverb's Pusher-compatible HTTP API), so a
 * `crdt.revoked` naming someone goes only where the others already see them. Null: not known
 * (no Reverb, an error) — the caller then names nobody.
 */
interface PresenceDirectory
{
    /** @return list<string>|null the user ids on presence-{$channel} */
    public function members(string $channel): ?array;
}
