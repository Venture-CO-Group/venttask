<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

/**
 * ventSSO's webhook signature (its docs/integration/webhooks.md): `t=<unix>,v1=<hex HMAC-SHA256 of
 * "<t>.<raw body>">`, at most five minutes old, compared in constant time.
 */
final class VentSsoWebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    public static function valid(string $raw, string $header, #[\SensitiveParameter] string $secret, ?int $now = null): bool
    {
        if ($secret === '' || preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) !== 1) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $m[1]) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1].'.'.$raw, $secret), $m[2]);
    }
}
