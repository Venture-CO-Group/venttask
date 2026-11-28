<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\Signatures;
use Illuminate\Support\Facades\Log;
use Throwable;
use Venture\Crypto\VentureCrypto;

/**
 * Signatures through the @venture/crypto-core PHP-FFI binding (v0.2.1+: strict Ed25519). Without
 * the library (or FFI) every verification is false — a verdict then counts as unchecked, never as clean.
 */
final class CryptoCoreSignatures implements Signatures
{
    private bool $warned = false;

    public function __construct(private readonly ?VentureCrypto $crypto) {}

    public static function fromConfig(): self
    {
        $library = (string) config('venttask.crypto.library');
        try {
            $crypto = $library !== '' && is_file($library) ? new VentureCrypto($library) : null;
        } catch (Throwable) {
            $crypto = null;
        }

        return new self($crypto);
    }

    public function verifyEd25519(string $publicKey, string $message, string $signature): bool
    {
        if ($this->crypto === null) {
            if (! $this->warned) {
                $this->warned = true;
                Log::warning('crypto_core_unavailable', ['event' => 'crypto_core_unavailable', 'use' => 'ed25519_verify']);
            }

            return false;
        }

        try {
            return $this->crypto->ed25519Verify($publicKey, $message, $signature);
        } catch (Throwable) {
            return false;
        }
    }
}
