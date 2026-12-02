<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

/**
 * ADR-0020: a personal API key is `vtk_` + 32 random bytes in base62 (43 characters, zero-padded) +
 * a 6-character base62 CRC32 of everything before it. The prefix and the checksum let secret
 * scanners find a leaked key without false hits and let a mistyped key fail before any lookup.
 * Stored as its SHA-256 only (256 random bits: no slow hash needed) and its first 8 characters.
 */
final class ApiTokenFormat
{
    public const PREFIX = 'vtk_';

    public const LENGTH = 53;

    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const BODY = 43;

    private const CHECK = 6;

    public static function generate(): string
    {
        return self::fromRandom(random_bytes(32));
    }

    /** The key for these 32 random bytes (deterministic: the known-answer tests pin the encoding). */
    public static function fromRandom(#[\SensitiveParameter] string $bytes): string
    {
        if (strlen($bytes) !== 32) {
            throw new \InvalidArgumentException('An API key takes exactly 32 random bytes.');
        }
        $body = self::base62($bytes, self::BODY);

        return self::PREFIX.$body.self::checksum($body);
    }

    /** The shape and the checksum — nothing else; a well-formed key may still be unknown. */
    public static function isWellFormed(string $token): bool
    {
        if (strlen($token) !== self::LENGTH || preg_match('/^vtk_[0-9A-Za-z]{49}$/', $token) !== 1) {
            return false;
        }

        return hash_equals(self::checksum(substr($token, 4, self::BODY)), substr($token, 4 + self::BODY));
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /** What the list shows: `vtk_` and the first four characters. */
    public static function prefix(#[\SensitiveParameter] string $token): string
    {
        return substr($token, 0, 8);
    }

    private static function checksum(string $body): string
    {
        return self::base62(pack('N', crc32(self::PREFIX.$body)), self::CHECK);
    }

    /** Big-endian bytes → base62, left-padded with '0' to $length characters. */
    private static function base62(string $bytes, int $length): string
    {
        /** @var list<int> $digits */
        $digits = array_values(unpack('C*', $bytes) ?: []);
        $out = '';
        while ($digits !== []) {
            $remainder = 0;
            $next = [];
            foreach ($digits as $digit) {
                $acc = $remainder * 256 + $digit;
                $quotient = intdiv($acc, 62);
                $remainder = $acc % 62;
                if ($next !== [] || $quotient > 0) {
                    $next[] = $quotient;
                }
            }
            $out = self::ALPHABET[$remainder].$out;
            $digits = $next;
        }

        return str_pad($out, $length, '0', STR_PAD_LEFT);
    }
}
