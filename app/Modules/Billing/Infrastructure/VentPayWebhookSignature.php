<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

/**
 * ventPay's v2 webhook signature (ventPay docs/webhook-consumers.md 1.1): the header
 * `X-VentPay-Signature-V2: t=<unix seconds>,v2=<hex sha256>[,v2=…]` over
 * "{t}\n{X-VentPay-Event-Id}\n{X-VentPay-Event}\n{raw body}", so the event id ventTask deduplicates on
 * and the type it branches on are signed too.
 *
 *  - `t` is digits only, exactly once, within ±tolerance seconds (a future stamp is as false as an old one);
 *  - the key is the hex string as it is (not hex-decoded);
 *  - during a key rotation several `v2=` come: any one matching is enough (at most four);
 *  - every signature is exactly 64 lower-case hex characters; compared in constant time.
 *
 * Fail-closed: an empty secret, a missing or malformed header, or an id / type with a line break never pass.
 */
final class VentPayWebhookSignature
{
    private const MAX_SIGNATURES = 4;

    public static function valid(string $header, string $eventId, string $eventType, string $rawBody, string $secret, int $tolerance = 300): bool
    {
        if ($secret === '' || $header === '' || $eventId === '' || $eventType === ''
            || preg_match('/[\r\n]/', $eventId.$eventType) === 1) {
            return false;
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $segment) {
            $pair = explode('=', trim($segment), 2);
            if (count($pair) !== 2) {
                return false;
            }
            [$key, $value] = [trim($pair[0]), trim($pair[1])];
            if ($key === 't') {
                if ($timestamp !== null || $value === '' || ! ctype_digit($value) || strlen($value) > 12) {
                    return false;
                }
                $timestamp = $value;
            } elseif ($key === 'v2') {
                if (preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
                    return false;
                }
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === [] || count($signatures) > self::MAX_SIGNATURES) {
            return false;
        }
        if (abs(now()->getTimestamp() - (int) $timestamp) > $tolerance) {
            return false;
        }
        // `t` as it came (the raw digits), not re-printed from an integer.
        $expected = hash_hmac('sha256', $timestamp."\n".$eventId."\n".$eventType."\n".$rawBody, $secret);
        $match = false;
        foreach ($signatures as $signature) {
            $match = hash_equals($expected, $signature) || $match;
        }

        return $match;
    }
}
