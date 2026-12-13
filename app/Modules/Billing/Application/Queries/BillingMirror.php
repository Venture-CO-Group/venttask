<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Queries;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * What ventTask last heard from ventPay about one workspace (subscriptions_mirror + entitlements), read
 * in that workspace's own scope (RLS) as the billing system actor — the caller may be any request or job.
 */
final class BillingMirror
{
    public const ACTOR = 'system:billing';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
    ) {}

    public static function context(string $workspaceId): WorkspaceContext
    {
        return WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner');
    }

    /**
     * @return array{plan: string|null, status: string|null, access: string|null, valid_until: CarbonImmutable|null,
     *               cancel_at_period_end: bool, etag: string|null, subscription_id: string|null, plan_version_id: string|null,
     *               subscription_state: string|null, seats_quantity: int|null, seats_changes: int, seats_deferred_until: CarbonImmutable|null, seats_refusal: string|null, seats_refusal_code: string|null, seats_refusal_at: CarbonImmutable|null, synced_at: CarbonImmutable|null,
     *               checked_at: CarbonImmutable|null, features: array<string, int|null>}|null
     */
    public function find(string $workspaceId): ?array
    {
        return $this->scope->run(self::context($workspaceId), function () use ($workspaceId): ?array {
            $row = $this->db->table('subscriptions_mirror')->where('workspace_id', $workspaceId)->first();
            if ($row === null) {
                return null;
            }
            $features = [];
            foreach ($this->db->table('entitlements')->where('workspace_id', $workspaceId)->get(['key', 'value']) as $feature) {
                $features[(string) $feature->key] = $feature->value === null ? null : (int) $feature->value;
            }

            return [
                'plan' => self::string($row->plan),
                'status' => self::string($row->status),
                'access' => self::string($row->access),
                'valid_until' => self::time($row->valid_until),
                'cancel_at_period_end' => (bool) $row->cancel_at_period_end,
                'etag' => self::string($row->etag),
                'subscription_id' => self::string($row->subscription_id),
                'plan_version_id' => self::string($row->plan_version_id),
                'subscription_state' => self::string($row->subscription_state),
                'seats_quantity' => $row->seats_quantity === null ? null : (int) $row->seats_quantity,
                'seats_changes' => (int) $row->seats_changes,
                'seats_deferred_until' => self::time($row->seats_deferred_until),
                'seats_refusal' => self::string($row->seats_refusal),
                'seats_refusal_code' => self::string($row->seats_refusal_code),
                'seats_refusal_at' => self::time($row->seats_refusal_at),
                'synced_at' => self::time($row->synced_at),
                'checked_at' => self::time($row->checked_at),
                'features' => $features,
            ];
        });
    }

    /**
     * The snapshot still counts: ventPay answered within the grace period (72 hours, ADR-0013) and it
     * names a plan the workspace may use. Anything else falls back to the default entitlements.
     *
     * @param  array{plan: string|null, access: string|null, synced_at: CarbonImmutable|null}  $mirror
     */
    public static function usable(array $mirror): bool
    {
        return $mirror['synced_at'] !== null
            && $mirror['synced_at']->greaterThanOrEqualTo(now()->subHours((int) config('venttask.ventpay.grace_hours', 72)))
            && $mirror['plan'] !== null
            && in_array($mirror['access'], ['full', 'read_only'], true);
    }

    /** @param  array{checked_at: CarbonImmutable|null}|null  $mirror */
    public static function due(?array $mirror): bool
    {
        return $mirror === null || $mirror['checked_at'] === null
            || $mirror['checked_at']->lessThan(now()->subSeconds((int) config('venttask.ventpay.refresh_seconds', 300)));
    }

    private static function string(mixed $value): ?string
    {
        return $value === null ? null : trim((string) $value);
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value);
    }
}
