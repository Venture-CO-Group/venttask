<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;

/** Tests only: a sealer that behaves like the real one (aad-bound, opaque) without the FFI library. */
final class FakeSecretSealer implements SecretSealer
{
    private string $key;

    public function __construct()
    {
        $this->key = sodium_crypto_secretbox_keygen();
    }

    public function available(): bool
    {
        return true;
    }

    public function seal(Secret $secret, string $aad): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($aad."\0".$secret->reveal(), $nonce, $this->key));
    }

    public function open(string $sealed, string $aad): Secret
    {
        $raw = (string) base64_decode($sealed, true);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);
        if ($plain === false || ! str_starts_with($plain, $aad."\0")) {
            throw new SealRefused;
        }

        return new Secret(substr($plain, strlen($aad) + 1));
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function needsRewrap(string $sealed): bool
    {
        return false;
    }

    public function rewrap(string $sealed, string $aad): string
    {
        $this->open($sealed, $aad);

        return $sealed;
    }

    public function keyIdOf(string $sealed): ?string
    {
        return 'fake';
    }

    public function activeKeyId(): ?string
    {
        return 'fake';
    }

    public function keyIds(): array
    {
        return ['fake'];
    }
}
