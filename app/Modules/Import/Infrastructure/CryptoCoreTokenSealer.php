<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secret;
use Throwable;

/**
 * ADR-0010 for the Asana token: the platform's envelope encryption (@venture/crypto-core, the
 * key-encryption key ring VENTTASK_TOKEN_KEK*, a fresh data key per token) with the run id as associated
 * data, so a sealed token moved to another run does not open. Since M6.8 the envelope itself lives in
 * Platform (the SecretSealer contract, shared with the Google Drive refresh token). Since M7.1 (ADR-0019)
 * new tokens are written as envelope v2 with the active key id; v1 tokens still open (as kid k0).
 */
final class CryptoCoreTokenSealer implements TokenSealer
{
    public function __construct(private readonly SecretSealer $sealer) {}

    public function available(): bool
    {
        return $this->sealer->available();
    }

    public function seal(SecretToken $token, string $aad): string
    {
        try {
            return $this->sealer->seal(new Secret($token->reveal()), $aad);
        } catch (Throwable) {
            throw ImportRefused::apiUnavailable();
        }
    }

    public function open(string $sealed, string $aad): SecretToken
    {
        try {
            return new SecretToken($this->sealer->open($sealed, $aad)->reveal());
        } catch (Throwable) {
            throw ImportRefused::apiUnavailable(); // tampered, another run's, or another key: never a partial secret
        }
    }
}
