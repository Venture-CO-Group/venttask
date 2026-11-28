<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * Signature verification through @venture/crypto-core — no crypto of our own, no raw libsodium
 * (platform rule; ADR-0015 superseded). Fails closed: anything short of a valid signature, the
 * library missing included, is false.
 */
interface Signatures
{
    /** Strict Ed25519 (RFC 8032): 32-byte public key, 64-byte signature. */
    public function verifyEd25519(string $publicKey, string $message, string $signature): bool;
}
