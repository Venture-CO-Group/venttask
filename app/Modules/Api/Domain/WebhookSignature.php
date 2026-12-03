<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

use App\Modules\Platform\Domain\Secret;

/**
 * ADR-0021: the Venture family's webhook signature, as ventSSO and ventMail sign theirs —
 * `X-VentTask-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>`. During a rotation
 * one v1 per live secret, the newest first (`t=…,v1=<new>,v1=<old>`). The HMAC key is the whole secret
 * as shown (`vtwh_…`). Receivers verify any v1 with hash_equals and a 5-minute tolerance on t.
 */
final class WebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    /** @param non-empty-list<Secret> $secrets the current secret first, then the previous one */
    public static function header(int $timestamp, string $body, array $secrets): string
    {
        $parts = ['t='.$timestamp];
        foreach ($secrets as $secret) {
            $parts[] = 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret->reveal());
        }

        return implode(',', $parts);
    }

    /**
     * The receiver's check (documented in the OpenAPI webhooks section; the tests run the same code).
     */
    public static function verify(string $header, string $body, string $secret, int $now): bool
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || abs($now - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
