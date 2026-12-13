<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\VentPayUnavailable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ventSSO machine-to-machine token for ventPay (client_credentials, `ventpay:*` scopes, RFC 8707
 * `resource` = ventPay's address, which ventSSO makes the `aud`). Cached encrypted until a minute
 * before it expires, forgotten after a 401. Never logged. Fail-closed: without credentials nothing
 * is called.
 */
final class VentPayTokenProvider
{
    private const SAFETY_MARGIN = 60;

    public function token(): string
    {
        $clientId = (string) config('venttask.ventpay.client_id');
        $secret = (string) config('venttask.ventpay.client_secret');
        $url = (string) config('venttask.ventpay.token_url');
        if ($clientId === '' || $secret === '' || $url === '') {
            throw new VentPayUnavailable('ventPay credentials are not configured.');
        }
        $cached = $this->cached();
        if ($cached !== null) {
            return $cached;
        }
        if (! self::secure($url)) {
            throw new VentPayUnavailable('The ventSSO token URL must be https.');
        }

        try {
            $response = Http::asForm()->withBasicAuth($clientId, $secret)->acceptJson()
                ->timeout((int) config('venttask.ventpay.timeout', 5))->connectTimeout((int) config('venttask.ventpay.connect_timeout', 3))
                ->withOptions(['allow_redirects' => false])
                ->post($url, array_filter([
                    'grant_type' => 'client_credentials',
                    'scope' => (string) config('venttask.ventpay.scope'),
                    'resource' => (string) config('venttask.ventpay.resource'),
                ], fn (string $value): bool => $value !== ''));
        } catch (Throwable $e) {
            Log::warning('ventpay.token_request_failed', ['event' => 'ventpay.token_request_failed', 'error' => $e::class]);

            throw new VentPayUnavailable('The ventSSO token request failed.');
        }
        $json = $response->successful() ? $response->json() : null;
        $token = is_array($json) ? ($json['access_token'] ?? null) : null;
        if (! is_string($token) || $token === '') {
            Log::warning('ventpay.token_rejected', ['event' => 'ventpay.token_rejected', 'status' => $response->status()]);

            throw new VentPayUnavailable('ventSSO gave no token for ventPay.');
        }
        $this->remember($token, is_array($json) && is_numeric($json['expires_in'] ?? null) ? (int) $json['expires_in'] : null);

        return $token;
    }

    public function forget(): void
    {
        Cache::forget($this->cacheKey());
    }

    /** https, except a local or test box (the same rule as the ventPay base URL). */
    public static function secure(string $url): bool
    {
        return str_starts_with($url, 'https://') || (App::environment(['local', 'testing']) && str_starts_with($url, 'http://'));
    }

    private function cacheKey(): string
    {
        return 'ventpay:m2m-token:'.hash('sha256', config('venttask.ventpay.client_id').'|'.config('venttask.ventpay.scope').'|'.config('venttask.ventpay.resource'));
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

    /** The JWT's `exp`, only for the cache lifetime; ventPay checks the signature. */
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
