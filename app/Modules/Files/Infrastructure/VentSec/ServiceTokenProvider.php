<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\VentSec;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A ventSSO machine-to-machine token (client_credentials, scope `ventsec.scan`, audience ventSec)
 * for the Scan API. Cached encrypted, keyed by client, scope and audience, until a minute before
 * it expires; forgotten after a 401. Never logged.
 */
final class ServiceTokenProvider
{
    private const SAFETY_MARGIN = 60;

    public function token(): ?string
    {
        $clientId = (string) config('venttask.ventsec.client_id');
        $secret = (string) config('venttask.ventsec.client_secret');
        $url = (string) config('venttask.ventsec.token_url');
        if ($clientId === '' || $secret === '') {
            return null;
        }
        $cached = $this->cached();
        if ($cached !== null) {
            return $cached;
        }
        if ($url === '' || ! SecureUrl::ok($url)) {
            Log::warning('ventsec.token_endpoint_unusable', ['event' => 'ventsec.token_endpoint_unusable']);

            return null;
        }

        try {
            $response = Http::asForm()->withBasicAuth($clientId, $secret)->acceptJson()
                ->timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false])
                ->post($url, array_filter([
                    'grant_type' => 'client_credentials',
                    'scope' => (string) config('venttask.ventsec.scope'),
                    'resource' => (string) config('venttask.ventsec.resource'),
                ], fn (string $value): bool => $value !== ''));
        } catch (Throwable $e) {
            Log::warning('ventsec.token_request_failed', ['event' => 'ventsec.token_request_failed', 'error' => $e::class]);

            return null;
        }
        $json = $response->successful() ? $response->json() : null;
        $token = is_array($json) ? ($json['access_token'] ?? null) : null;
        if (! is_string($token) || $token === '') {
            Log::warning('ventsec.token_rejected', ['event' => 'ventsec.token_rejected', 'status' => $response->status()]);

            return null;
        }
        $this->remember($token, is_array($json) && is_numeric($json['expires_in'] ?? null) ? (int) $json['expires_in'] : null);

        return $token;
    }

    public function forget(): void
    {
        Cache::forget($this->cacheKey());
    }

    private function cacheKey(): string
    {
        return 'ventsec:m2m-token:'.hash('sha256', config('venttask.ventsec.client_id').'|'.config('venttask.ventsec.scope').'|'.config('venttask.ventsec.resource'));
    }

    private function cached(): ?string
    {
        $sealed = Cache::get($this->cacheKey());
        if (! is_string($sealed)) {
            return null;
        }

        try {
            return Crypt::decryptString($sealed);
        } catch (DecryptException) {
            return null;
        }
    }

    private function remember(string $token, ?int $expiresIn): void
    {
        $remaining = $expiresIn;
        $exp = $this->jwtExpiry($token);
        if ($exp !== null) {
            $left = $exp - now()->getTimestamp();
            $remaining = $remaining === null ? $left : min($remaining, $left);
        }
        $ttl = ($remaining ?? 0) - self::SAFETY_MARGIN;
        if ($ttl > 0) {
            Cache::put($this->cacheKey(), Crypt::encryptString($token), $ttl);
        }
    }

    /** The JWT's `exp`, only for the cache lifetime; ventSec checks the signature. */
    private function jwtExpiry(string $token): ?int
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), false), true);

        return is_array($payload) && is_numeric($payload['exp'] ?? null) ? (int) $payload['exp'] : null;
    }
}
