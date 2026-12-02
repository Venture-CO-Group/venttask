<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;

/**
 * Envelope encryption of a stored secret (ADR-0010): a fresh data key per secret, wrapped under a
 * key-encryption key from the environment, the secret sealed under the data key with associated data
 * that binds it to its row. The live driver is @venture/crypto-core; without the library or the key the
 * null driver refuses — there is no "temporary" own crypto.
 *
 * ADR-0019 (KEK rotation): the keys form a ring by kid, one of them active; the envelope names its kid.
 */
interface SecretSealer
{
    public const UNAVAILABLE_LIBRARY = 'crypto_library';

    public const UNAVAILABLE_KEY_RING = 'key_ring';

    public function available(): bool;

    /** Why available() is false — the crypto-core library / FFI, or the key ring — or null when it is available. */
    public function unavailableReason(): ?string;

    /** @throws SealRefused */
    public function seal(Secret $secret, string $aad): string;

    /** @throws SealRefused */
    public function open(string $sealed, string $aad): Secret;

    /** True unless the envelope is v2 under the active kid (an unreadable one is true as well). */
    public function needsRewrap(string $sealed): bool;

    /**
     * The same secret with its data key wrapped under the active kid: the ct (and so the aad binding)
     * is unchanged, and the result is returned only after it fully opens with $aad.
     *
     * @throws SealRefused
     */
    public function rewrap(string $sealed, string $aad): string;

    /** The kid the envelope names (v1 = "k0"), or null when it is not a well-formed envelope. */
    public function keyIdOf(string $sealed): ?string;

    /** The kid new secrets are sealed with, or null when the key ring is not usable. */
    public function activeKeyId(): ?string;

    /** @return list<string> the kids in the key ring */
    public function keyIds(): array;
}
