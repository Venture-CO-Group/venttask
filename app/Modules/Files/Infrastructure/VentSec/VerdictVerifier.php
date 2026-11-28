<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\VentSec;

use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Checks the Ed25519 signature ventSec puts on a scan verdict (libsodium; no crypto of our own).
 * The signed message is the prefix plus the JCS form of the signed fields only — transport fields
 * (cached, stale, declared_ext…) are not part of it. Ported from ventMail; vectors in
 * tests/Fixtures/ventsec/scan-verdict.json come from ventSec's generator, not from this code.
 */
final class VerdictVerifier
{
    private const PREFIX = "ventsec.scan-verdict.v1\n";

    /** All required except `ref`, which is left out of the signature when null or missing. */
    public const SIGNED_FIELDS = [
        'scan_id', 'key_id', 'ref', 'requester', 'sha256', 'size', 'detected_type', 'verdict', 'binary_verdict',
        'recommended_action', 'flagged', 'profile', 'steps', 'engine_versions', 'stale_signatures', 'scanned_at',
    ];

    /** @param  stdClass  $response  the body as `json_decode(…, false)` gives it */
    public function verify(stdClass $response, string $publicKey): bool
    {
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        $signature = $response->signature ?? null;
        if (! is_string($signature) || preg_match('/^[A-Za-z0-9_-]{86}$/', $signature) !== 1) {
            return false;
        }
        $raw = base64_decode(strtr($signature, '-_', '+/').'==', true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($raw, self::PREFIX.Jcs::canonicalize($this->signedPayload($response)), $publicKey);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function signedPayload(stdClass $response): array
    {
        $payload = [];
        foreach (self::SIGNED_FIELDS as $field) {
            if ($field === 'ref') {
                if (($response->ref ?? null) !== null) {
                    $payload['ref'] = $response->ref;
                }

                continue;
            }
            if (! property_exists($response, $field)) {
                throw new InvalidArgumentException("Signed field missing: {$field}");
            }
            $payload[$field] = $response->{$field};
        }

        return $payload;
    }
}
