<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * M6.13 (H19): ventSSO's Admin API GET /api/admin/v1/users/{id} with the existing M2M key (client
 * credentials, scope admin:users:read — to be added to the key: HUMAN-QUEUE H70). Only a 404 with
 * ventSSO's body {"error":"not_found"} is "gone"; anything else (another 404 included) is "no
 * answer". Does nothing while VENTSSO_RECONCILE_LIVE=false.
 */
final class VentSsoAccountCheck implements SsoAccountCheck
{
    private const SCOPE = 'admin:users:read';

    public function __construct(private readonly Http $http, private readonly Cache $cache) {}

    public function exists(string $sub): ?bool
    {
        if (! config('venttask.live_flags.ventsso_reconcile') || preg_match('/^[1-9][0-9]{0,18}$/', $sub) !== 1) {
            return null;
        }
        $base = rtrim((string) config('venttask.ventsso.base_url'), '/');
        try {
            $token = $this->cache->remember('ventsso-admin-token:'.self::SCOPE, 600, function () use ($base): string {
                $token = $this->http->asForm()->timeout(5)->post($base.'/oauth/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => config('venttask.ventsso.admin_client_id'),
                    'client_secret' => config('venttask.ventsso.admin_client_secret'),
                    'scope' => self::SCOPE,
                    'resource' => $base.'/api/admin/v1',
                ])->throw()->json('access_token');
                // Review nit: an empty token is a failure, never something to keep for ten minutes.
                if (! is_string($token) || $token === '') {
                    throw new RuntimeException('ventSSO returned no access token.');
                }

                return $token;
            });
            $response = $this->http->withToken($token)->acceptJson()->timeout(8)->get($base.'/api/admin/v1/users/'.$sub);
        } catch (Throwable $e) {
            Log::warning('identity.reconcile_unavailable', ['event' => 'identity.reconcile_unavailable', 'sub' => $sub, 'error' => $e::class]);

            return null;
        }
        $status = $response->status();
        if ($status === 404) {
            // Review S3 (d): only ventSSO's own "not found" means gone — a proxy's or a wrong host's 404 does not.
            if ($response->json('error') === 'not_found') {
                return false;
            }
            Log::warning('identity.reconcile_unexpected_404', ['event' => 'identity.reconcile_unexpected_404', 'sub' => $sub]);

            return null;
        }

        return $status >= 200 && $status < 300 ? true : null;
    }
}
