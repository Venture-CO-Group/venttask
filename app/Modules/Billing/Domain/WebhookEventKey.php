<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

/**
 * ventPay's event ids are UUIDs; ventTask's consumer markers (processed_events) are 26 characters.
 * The marker is the first 128 bits of the id's SHA-256 in Crockford base32 — one marker per event,
 * the same on every retry (ventPay sends the same X-VentPay-Event-Id each time).
 */
final class WebhookEventKey
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function of(string $eventId): string
    {
        $bits = '00';
        foreach (str_split(substr(hash('sha256', strtolower($eventId), true), 0, 16)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 5) as $chunk) {
            $key .= self::ALPHABET[(int) bindec($chunk)];
        }

        return $key;
    }
}
