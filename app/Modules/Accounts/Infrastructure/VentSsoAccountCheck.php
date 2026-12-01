<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M6.13 (H19): ventSSO's Admin API GET /api/admin/v1/users/{id} with the existing M2M key (client
 * credentials, scope admin:users:read — to be added to the key: HUMAN-QUEUE H19). 404 is the only
 * "gone"; any other failure is "no answer". Does nothing while VENTSSO_RECONCILE_LIVE=false.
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
            $token = $this->cache->remember('ventsso-admin-token:'.self::SCOPE, 600, fn (): string => (string) $this->http->asForm()->timeout(5)->post($base.'/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => config('venttask.ventsso.admin_client_id'),
                'client_secret' => config('venttask.ventsso.admin_client_secret'),
                'scope' => self::SCOPE,
                'resource' => $base.'/api/admin/v1',
            ])->throw()->json('access_token'));
            $status = $this->http->withToken($token)->acceptJson()->timeout(8)->get($base.'/api/admin/v1/users/'.$sub)->status();
        } catch (Throwable $e) {
            Log::warning('identity.reconcile_unavailable', ['event' => 'identity.reconcile_unavailable', 'sub' => $sub, 'error' => $e::class]);

            return null;
        }

        return match (true) {
            $status === 404 => false,
            $status >= 200 && $status < 300 => true,
            default => null,
        };
    }
}
