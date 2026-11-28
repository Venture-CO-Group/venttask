<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\SecretToken;
use RuntimeException;

/** Tests only: a sealer that behaves like the real one (aad-bound, opaque) without the FFI library. */
final class FakeTokenSealer implements TokenSealer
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

    public function seal(SecretToken $token, string $aad): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($aad."\0".$token->reveal(), $nonce, $this->key));
    }

    public function open(string $sealed, string $aad): SecretToken
    {
        $raw = (string) base64_decode($sealed, true);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);
        if ($plain === false || ! str_starts_with($plain, $aad."\0")) {
            throw new RuntimeException('not this run');
        }

        return new SecretToken(substr($plain, strlen($aad) + 1));
    }
}
