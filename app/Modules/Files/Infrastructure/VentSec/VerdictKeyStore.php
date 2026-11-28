<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\VentSec;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ventSec's published verdict keys (`/.well-known/ventsec-verdict-keys.json`, Ed25519 JWKs whose
 * kid is the first 16 hex of the key's SHA-256), cached; optionally pinned to known kids. An
 * unknown kid triggers at most one refetch a minute (key rotation), a failed fetch a short pause.
 */
final class VerdictKeyStore
{
    private const CACHE_KEY = 'ventsec:verdict-keys';

    private const FAILURE_COOLDOWN = 'ventsec:verdict-keys:failed';

    private const REFETCH_COOLDOWN = 'ventsec:verdict-keys:refetch';

    /** The raw 32-byte public key, or null. */
    public function find(string $keyId): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);
        $keys = is_array($cached) ? $this->pinned($cached) : [];
        $fetched = false;
        if ($keys === []) {
            $keys = $this->fetch();
            $fetched = true;
        }
        if (isset($keys[$keyId])) {
            return $keys[$keyId];
        }
        if (! $fetched && Cache::add(self::REFETCH_COOLDOWN, 1, 60)) {
            $keys = $this->fetch();
        }

        return $keys[$keyId] ?? null;
    }

    /** @return array<string, string> kid → raw key; empty (and not cached) on failure */
    private function fetch(): array
    {
        if (Cache::has(self::FAILURE_COOLDOWN)) {
            return [];
        }
        $keys = $this->download();
        if ($keys === []) {
            Cache::put(self::FAILURE_COOLDOWN, 1, 30);

            return [];
        }
        Cache::put(self::CACHE_KEY, $keys, (int) config('venttask.ventsec.keys_cache_ttl'));
        $pinned = $this->pinned($keys);
        if ($pinned === []) {
            Cache::put(self::FAILURE_COOLDOWN, 1, 30);
        }

        return $pinned;
    }

    /**
     * @param  array<mixed>  $keys
     * @return array<string, string>
     */
    private function pinned(array $keys): array
    {
        $keys = array_filter($keys, fn ($key, $kid): bool => is_string($kid) && is_string($key), ARRAY_FILTER_USE_BOTH);
        $pins = (array) config('venttask.ventsec.verdict_key_pins');

        return $pins === [] ? $keys : array_intersect_key($keys, array_flip($pins));
    }

    /** @return array<string, string> */
    private function download(): array
    {
        $url = (string) config('venttask.ventsec.keys_url') ?: rtrim((string) config('venttask.ventsec.scan_url'), '/').'/.well-known/ventsec-verdict-keys.json';
        if (! SecureUrl::ok($url)) {
            return [];
        }

        try {
            $response = Http::acceptJson()->timeout(5)->connectTimeout(3)->withOptions(['allow_redirects' => false])->get($url);
        } catch (Throwable $e) {
            Log::warning('ventsec.keys_fetch_failed', ['event' => 'ventsec.keys_fetch_failed', 'error' => $e::class]);

            return [];
        }
        $document = $response->successful() ? $response->json() : null;
        if (! is_array($document) || ! is_array($document['keys'] ?? null)) {
            Log::warning('ventsec.keys_unusable', ['event' => 'ventsec.keys_unusable', 'status' => $response->status()]);

            return [];
        }
        $keys = [];
        foreach ($document['keys'] as $jwk) {
            $raw = $this->parse($jwk);
            if ($raw !== null && is_array($jwk)) {
                $keys[(string) $jwk['kid']] = $raw;
            }
        }

        return $keys;
    }

    private function parse(mixed $jwk): ?string
    {
        if (! is_array($jwk) || ($jwk['kty'] ?? null) !== 'OKP' || ($jwk['crv'] ?? null) !== 'Ed25519'
            || ! is_string($jwk['kid'] ?? null) || ! is_string($jwk['x'] ?? null)) {
            return null;
        }
        $raw = base64_decode(strtr($jwk['x'], '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }

        return hash_equals(substr(hash('sha256', $raw), 0, 16), $jwk['kid']) ? $raw : null;
    }
}
