<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Illuminate\Contracts\Cache\Repository;

/**
 * A membership revoked in ventSSO must not live on in an open session until the next sign-in.
 * Until ventSSO's membership.changed webhook is wired (TODO ventSSO, HUMAN-QUEUE H2 / M3.1) the
 * mirror is refreshed at most once per window per account.
 */
final class ResyncMembershipsIfStale
{
    public function __construct(
        private readonly MembershipMirror $mirror,
        private readonly Repository $cache,
    ) {}

    public function handle(string $sub): void
    {
        $key = MembershipMirror::SYNCED_AT_KEY.$sub;
        $syncedAt = $this->cache->get($key);
        $window = (int) config('venttask.tenancy.membership_resync_seconds');

        if (is_int($syncedAt) && now()->getTimestamp() - $syncedAt <= $window) {
            return;
        }

        $this->mirror->syncFor($sub); // records the new sync time itself
    }
}
