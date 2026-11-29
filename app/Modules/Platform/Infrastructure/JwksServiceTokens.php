<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\ServiceTokens;
use App\Modules\Platform\Domain\ServiceCaller;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Throwable;

/**
 * H36: ventSSO service tokens (M2M access tokens, RS256 JWTs) checked against ventSSO's JWKS —
 * the signature with RS256 only (never the token's own choice), the issuer, the audience (this
 * app's internal API, the `resource` the caller asked for), the expiry; the caller is the token's
 * `client_id`, its rights the `scopes` claim. Anything else: no caller. firebase/php-jwt, owner-approved.
 */
final class JwksServiceTokens implements ServiceTokens
{
    public function __construct(private readonly Http $http, private readonly Cache $cache) {}

    public function enabled(): bool
    {
        return true;
    }

    public function caller(string $bearer): ?ServiceCaller
    {
        $base = rtrim((string) config('venttask.ventsso.base_url'), '/');
        try {
            /** @var array{keys: list<array<string, mixed>>} $jwks */
            $jwks = $this->cache->remember('ventsso-jwks', 3600, fn (): array => (array) $this->http->timeout(5)->get($base.'/.well-known/jwks.json')->throw()->json());
            JWT::$leeway = 30;
            $claims = (array) JWT::decode($bearer, JWK::parseKeySet($jwks, 'RS256'));
        } catch (Throwable) {
            return null;
        }
        $audience = (string) config('venttask.internal_api.audience');
        $aud = (array) ($claims['aud'] ?? []);
        if (($claims['iss'] ?? null) !== (string) config('venttask.internal_api.issuer', $base) || ! in_array($audience, $aud, true)) {
            return null;
        }
        $clientId = $claims['client_id'] ?? null;
        if (! is_string($clientId) || $clientId === '') {
            return null;
        }
        $scopes = array_values(array_filter((array) ($claims['scopes'] ?? explode(' ', (string) ($claims['scope'] ?? ''))), 'is_string'));

        return new ServiceCaller($clientId, $scopes);
    }
}
