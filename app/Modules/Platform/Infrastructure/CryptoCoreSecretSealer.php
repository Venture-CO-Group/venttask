<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;
use Throwable;
use Venture\Crypto\VentureCrypto;

/**
 * ADR-0010 with @venture/crypto-core (XChaCha20-Poly1305): every secret gets its own data key, which
 * is wrapped under the key-encryption key from the environment (VENTTASK_TOKEN_KEK); the secret is
 * sealed under the data key with the caller's associated data, so a sealed secret moved to another
 * row does not open. No primitive of our own: the library does all the cryptography. The envelope
 * ({v: 1, dek, ct}, base64 JSON) is the one the Asana import has used since M5.
 */
final class CryptoCoreSecretSealer implements SecretSealer
{
    private const VERSION = 1;

    public function __construct(
        private readonly ?VentureCrypto $crypto,
        #[\SensitiveParameter] private readonly ?string $kek,
    ) {}

    public static function fromConfig(): self
    {
        $library = (string) config('venttask.crypto.library');
        $kek = base64_decode((string) config('venttask.crypto.token_kek'), true);
        try {
            $crypto = class_exists(VentureCrypto::class) && $library !== '' && is_file($library) ? new VentureCrypto($library) : null;
        } catch (Throwable) {
            $crypto = null; // FFI not allowed here, or the library missing: nothing is sealed
        }

        return new self($crypto, is_string($kek) && strlen($kek) === 32 ? $kek : null);
    }

    public function available(): bool
    {
        return $this->crypto !== null && $this->kek !== null;
    }

    public function seal(Secret $secret, string $aad): string
    {
        [$crypto, $kek] = $this->ready();

        try {
            $dek = $crypto->randomBytes(32);

            return base64_encode((string) json_encode([
                'v' => self::VERSION,
                'dek' => base64_encode($crypto->wrapKey($kek, $dek)),
                'ct' => base64_encode($crypto->seal($dek, $aad, $secret->reveal())),
            ], JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw new SealRefused; // never a trace with key or secret arguments in it
        }
    }

    public function open(string $sealed, string $aad): Secret
    {
        [$crypto, $kek] = $this->ready();
        $envelope = json_decode((string) base64_decode($sealed, true), true);
        if (! is_array($envelope) || ($envelope['v'] ?? null) !== self::VERSION || ! is_string($envelope['dek'] ?? null) || ! is_string($envelope['ct'] ?? null)) {
            throw new SealRefused;
        }

        try {
            $dek = $crypto->unwrapKey($kek, (string) base64_decode($envelope['dek'], true));

            return new Secret($crypto->open($dek, $aad, (string) base64_decode($envelope['ct'], true)));
        } catch (Throwable) {
            throw new SealRefused; // tampered, another row's, or another key: never a partial secret
        }
    }

    /** @return array{0: VentureCrypto, 1: string} */
    private function ready(): array
    {
        if ($this->crypto === null || $this->kek === null) {
            throw new SealRefused;
        }

        return [$this->crypto, $this->kek];
    }
}
