<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

/**
 * ventPay's features (key → limit, null = unlimited, 0 = not in the plan) onto ventTask's entitlement
 * keys (spec 16), shaped by the defaults: a boolean key is on for any limit but 0, a numeric key is the
 * limit, unlimited as UNLIMITED. A key ventPay does not send keeps its default (fails open, ADR-0013):
 * every plan in ventPay's catalog should list every key. Keys ventTask does not know are dropped.
 */
final class EntitlementMapping
{
    /**
     * "Unlimited" for a numeric key: large enough for any plan, small enough that `storage.gb` in
     * bytes (× 1024³) stays an integer.
     */
    public const UNLIMITED = 1_000_000;

    /**
     * @param  array<string, int|null>  $features
     * @param  array<string, int|bool>  $defaults
     * @return array<string, int|bool>
     */
    public static function map(array $features, array $defaults): array
    {
        $values = [];
        foreach ($defaults as $key => $default) {
            if (! array_key_exists($key, $features)) {
                $values[$key] = $default;

                continue;
            }
            $limit = $features[$key];
            $values[$key] = is_bool($default)
                ? ($limit === null || $limit > 0)
                : ($limit === null ? self::UNLIMITED : min(self::UNLIMITED, max(0, $limit)));
        }

        return $values;
    }
}
