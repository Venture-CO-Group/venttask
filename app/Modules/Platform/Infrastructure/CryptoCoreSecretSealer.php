<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;
use Illuminate\Support\Facades\Log;
use Throwable;
use Venture\Crypto\VentureCrypto;

/**
 * ADR-0010 with @venture/crypto-core (XChaCha20-Poly1305): every secret gets its own data key, which
 * is wrapped under a key-encryption key; the secret is sealed under the data key with the caller's
 * associated data, so a sealed secret moved to another row does not open. No primitive of our own:
 * the library does all the cryptography.
 *
 * ADR-0019 (KEK rotation): the envelope names its key — v2 `{v: 2, kid, dek, ct}` (base64 JSON) — and
 * the keys come from a ring (KeyRing). seal() always writes v2 with the active kid; open() picks the
 * key by kid, and a v1 envelope (`{v: 1, dek, ct}`, the Asana import's since M5) is "k0". rewrap()
 * moves the data key under the active kid: the ct bytes, and so the aad binding, do not change.
 */
final class CryptoCoreSecretSealer implements SecretSealer
{
    private const V1 = 1;

    private const V2 = 2;

    public function __construct(
        private readonly ?VentureCrypto $crypto,
        private readonly KeyRing $ring,
    ) {}

    public static function fromConfig(): self
    {
        $library = (string) config('venttask.crypto.library');
        try {
            $crypto = class_exists(VentureCrypto::class) && $library !== '' && is_file($library) ? new VentureCrypto($library) : null;
        } catch (Throwable) {
            $crypto = null; // FFI not allowed here, or the library missing: nothing is sealed
        }

        return new self($crypto, KeyRing::fromConfig(
            self::configString('venttask.crypto.token_kek'),
            self::configString('venttask.crypto.token_keks'),
            self::configString('venttask.crypto.token_kek_active'),
        ));
    }

    public function available(): bool
    {
        return $this->crypto !== null && $this->ring->usable();
    }

    public function unavailableReason(): ?string
    {
        return match (true) {
            $this->crypto === null => self::UNAVAILABLE_LIBRARY,
            ! $this->ring->usable() => self::UNAVAILABLE_KEY_RING,
            default => null,
        };
    }

    public function seal(Secret $secret, string $aad): string
    {
        [$crypto, $kid, $kek] = $this->ready();

        try {
            $dek = $crypto->randomBytes(32);

            return self::encode($kid, $crypto->wrapKey($kek, $dek), $crypto->seal($dek, $aad, $secret->reveal()));
        } catch (Throwable) {
            throw new SealRefused; // never a trace with key or secret arguments in it
        }
    }

    public function open(string $sealed, string $aad): Secret
    {
        [$crypto] = $this->ready();
        [$kid, $wrapped, $ct] = $this->parse($sealed) ?? throw new SealRefused;
        $kek = $this->kekFor($kid);

        try {
            return new Secret($crypto->open($crypto->unwrapKey($kek, $wrapped), $aad, $ct));
        } catch (Throwable) {
            throw new SealRefused; // tampered, another row's, or another key: never a partial secret
        }
    }

    public function needsRewrap(string $sealed): bool
    {
        $parsed = $this->parse($sealed);

        return $parsed === null || $parsed[3] === self::V1 || $parsed[0] !== $this->ring->activeKid();
    }

    public function rewrap(string $sealed, string $aad): string
    {
        [$crypto, $activeKid, $activeKek] = $this->ready();
        [$kid, $wrapped, $ct] = $this->parse($sealed) ?? throw new SealRefused;
        $kek = $this->kekFor($kid);

        try {
            $rewrapped = self::encode($activeKid, $crypto->wrapKey($activeKek, $crypto->unwrapKey($kek, $wrapped)), $ct);
        } catch (Throwable) {
            throw new SealRefused;
        }
        // ADR-0019: the new envelope is written only after it fully opens for its own row.
        $this->open($rewrapped, $aad);

        return $rewrapped;
    }

    public function keyIdOf(string $sealed): ?string
    {
        return $this->parse($sealed)[0] ?? null;
    }

    public function activeKeyId(): ?string
    {
        return $this->ring->activeKid();
    }

    public function keyIds(): array
    {
        return $this->ring->kids();
    }

    /** @return array{0: VentureCrypto, 1: string, 2: string} */
    private function ready(): array
    {
        $kid = $this->ring->activeKid();
        if ($this->crypto === null || $kid === null) {
            throw new SealRefused;
        }

        return [$this->crypto, $kid, (string) $this->ring->key($kid)];
    }

    private function kekFor(string $kid): string
    {
        $kek = $this->ring->key($kid);
        if ($kek === null) {
            // The kid passed the pattern check in parse(): it is a short ASCII id, never key material.
            Log::warning('secret.kid_unknown', ['event' => 'secret.kid_unknown', 'kid' => $kid]);

            throw new SealRefused;
        }

        return $kek;
    }

    /**
     * A v1 envelope is exactly {v, dek, ct}, a v2 exactly {v, kid, dek, ct}; dek and ct canonical base64.
     *
     * @return array{0: string, 1: string, 2: string, 3: int}|null kid, wrapped data key, ct, version
     */
    private function parse(string $sealed): ?array
    {
        $json = base64_decode($sealed, true);
        $envelope = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($envelope)) {
            return null;
        }
        $version = $envelope['v'] ?? null;
        $kid = match (true) {
            $version === self::V1 && array_keys($envelope) === ['v', 'dek', 'ct'] => KeyRing::LEGACY_KID,
            $version === self::V2 && array_keys($envelope) === ['v', 'kid', 'dek', 'ct'] && is_string($envelope['kid']) && preg_match(KeyRing::KID_PATTERN, $envelope['kid']) === 1 => $envelope['kid'],
            default => null,
        };
        $dek = self::canonicalBase64($envelope['dek'] ?? null);
        $ct = self::canonicalBase64($envelope['ct'] ?? null);

        return $kid === null || ! is_string($dek) || ! is_string($ct) || $dek === '' || $ct === '' ? null : [$kid, $dek, $ct, $version];
    }

    /** Strict base64 that re-encodes to itself (base64_decode's strict mode still skips whitespace). */
    private static function canonicalBase64(mixed $value): string|false
    {
        $raw = is_string($value) ? base64_decode($value, true) : false;

        return is_string($raw) && base64_encode($raw) === $value ? $raw : false;
    }

    private static function encode(string $kid, string $wrapped, string $ct): string
    {
        return base64_encode((string) json_encode([
            'v' => self::V2,
            'kid' => $kid,
            'dek' => base64_encode($wrapped),
            'ct' => base64_encode($ct),
        ], JSON_THROW_ON_ERROR));
    }

    private static function configString(string $key): ?string
    {
        $value = config($key);

        return is_string($value) ? $value : null;
    }
}
