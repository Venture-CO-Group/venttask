<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;

/**
 * Envelope encryption of a stored secret (ADR-0010): a fresh data key per secret, wrapped under the
 * key-encryption key from the environment (VENTTASK_TOKEN_KEK), the secret sealed under the data key
 * with associated data that binds it to its row. The live driver is @venture/crypto-core; without the
 * library or the key the null driver refuses — there is no "temporary" own crypto.
 */
interface SecretSealer
{
    public function available(): bool;

    /** @throws SealRefused */
    public function seal(Secret $secret, string $aad): string;

    /** @throws SealRefused */
    public function open(string $sealed, string $aad): Secret;
}
