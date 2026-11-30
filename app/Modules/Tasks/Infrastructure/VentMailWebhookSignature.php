<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

/**
 * ventMail's inbound webhook signature (H40, the ventSSO webhook's scheme): header
 * `X-VentMail-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">`, at most five minutes
 * old either way, compared in constant time. A replay inside the window is harmless: every message is
 * processed once (processed_events).
 */
final class VentMailWebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    public static function valid(string $raw, string $header, #[\SensitiveParameter] string $secret, ?int $now = null): bool
    {
        if ($secret === '' || preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', $header, $m) !== 1) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $m[1]) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1].'.'.$raw, $secret), $m[2]);
    }

    /** For tests and ventMail's own docs: the header for a body at a time. */
    public static function header(string $raw, #[\SensitiveParameter] string $secret, int $time): string
    {
        return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$raw, $secret);
    }
}
