<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Contracts;

use App\Modules\Import\Domain\SecretToken;

/**
 * Envelope encryption of the Asana or monday.com token for the duration of one run (ADR-0010): a fresh data
 * key per token under a key-encryption key from the environment, bound to the run (`aad`). The
 * live driver uses @venture/crypto-core; until it is installed (HUMAN-QUEUE H28) the null driver
 * refuses, so the API import is not offered — there is no "temporary" own crypto.
 */
interface TokenSealer
{
    public function available(): bool;

    public function seal(SecretToken $token, string $aad): string;

    public function open(string $sealed, string $aad): SecretToken;
}
