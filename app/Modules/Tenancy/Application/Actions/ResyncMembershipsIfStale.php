<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Log;
use Throwable;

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

    /** After a failed sync (ventSSO down) wait this long before asking again. */
    private const FAILURE_BACKOFF_SECONDS = 60;

    public function handle(string $sub): void
    {
        $now = now()->getTimestamp();
        $syncedAt = $this->cache->get(MembershipMirror::SYNCED_AT_KEY.$sub);
        $failedAt = $this->cache->get('tenancy:memberships-sync-failed-at:'.$sub);
        $window = (int) config('venttask.tenancy.membership_resync_seconds');

        if (is_int($syncedAt) && $now - $syncedAt <= $window) {
            return;
        }
        if (is_int($failedAt) && $now - $failedAt <= self::FAILURE_BACKOFF_SECONDS) {
            $this->assertNotTooStale($syncedAt, $now);

            return;
        }

        try {
            $this->mirror->syncFor($sub); // records the new sync time itself
        } catch (Throwable $e) {
            // Decision: an outage of ventSSO must not take ventTask down. The last mirrored
            // memberships keep serving (revocations wait for the next successful sync) and the
            // failure is logged; the backoff keeps us from hammering ventSSO on every request.
            $this->cache->put('tenancy:memberships-sync-failed-at:'.$sub, $now, self::FAILURE_BACKOFF_SECONDS * 2);
            Log::warning('membership_resync_failed', [
                'event' => 'membership_resync_failed',
                'sub' => $sub,
                'exception' => $e::class,
            ]);

            $this->assertNotTooStale($syncedAt, $now);
        }
    }

    /** Fail closed once the mirror is older than the cap: revocations must not live on forever. */
    private function assertNotTooStale(mixed $syncedAt, int $now): void
    {
        $cap = (int) config('venttask.tenancy.membership_max_staleness_seconds');

        if (! is_int($syncedAt) || $now - $syncedAt > $cap) {
            abort(503);
        }
    }
}
