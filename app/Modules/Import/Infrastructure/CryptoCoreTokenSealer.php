<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use Throwable;
use Venture\Crypto\VentureCrypto;

/**
 * ADR-0010 with @venture/crypto-core (XChaCha20-Poly1305): every token gets its own data key,
 * which is wrapped under the key-encryption key from the environment (VENTTASK_TOKEN_KEK); the
 * token is sealed under the data key with the run id as associated data, so a sealed token moved
 * to another run does not open. No primitive of our own: the library does all the cryptography.
 */
final class CryptoCoreTokenSealer implements TokenSealer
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
            $crypto = $library !== '' && is_file($library) ? new VentureCrypto($library) : null;
        } catch (Throwable) {
            $crypto = null; // FFI not allowed here, or the library missing: the API import stays closed
        }

        return new self($crypto, is_string($kek) && strlen($kek) === 32 ? $kek : null);
    }

    public function available(): bool
    {
        return $this->crypto !== null && $this->kek !== null;
    }

    public function seal(SecretToken $token, string $aad): string
    {
        [$crypto, $kek] = $this->ready();

        try {
            $dek = $crypto->randomBytes(32);

            return base64_encode((string) json_encode([
                'v' => self::VERSION,
                'dek' => base64_encode($crypto->wrapKey($kek, $dek)),
                'ct' => base64_encode($crypto->seal($dek, $aad, $token->reveal())),
            ], JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw ImportRefused::apiUnavailable(); // never a trace with key or token arguments in it
        }
    }

    public function open(string $sealed, string $aad): SecretToken
    {
        [$crypto, $kek] = $this->ready();
        $envelope = json_decode((string) base64_decode($sealed, true), true);
        if (! is_array($envelope) || ($envelope['v'] ?? null) !== self::VERSION || ! is_string($envelope['dek'] ?? null) || ! is_string($envelope['ct'] ?? null)) {
            throw ImportRefused::apiUnavailable();
        }

        try {
            $dek = $crypto->unwrapKey($kek, (string) base64_decode($envelope['dek'], true));

            return new SecretToken($crypto->open($dek, $aad, (string) base64_decode($envelope['ct'], true)));
        } catch (Throwable) {
            throw ImportRefused::apiUnavailable(); // tampered, another run's, or another key: never a partial secret
        }
    }

    /** @return array{0: VentureCrypto, 1: string} */
    private function ready(): array
    {
        if ($this->crypto === null || $this->kek === null) {
            throw ImportRefused::apiUnavailable();
        }

        return [$this->crypto, $this->kek];
    }
}
