<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * M6.13 (H19; owner decision 2026-12-02): ventSSO v1.12's batch question
 * `POST /api/admin/v1/users/exists` `{ids: [≤ 500]}` → `{data: {"<id>": true|false}}` with the
 * existing M2M key (client credentials, scope `admin:users:exists` — to be added to the key:
 * HUMAN-QUEUE H70). ventSSO answers false only when the user row is gone. Anything but a 200 with
 * a boolean for every id asked is "no usable answer" for the whole batch (the run stops). A sub
 * that is not a ventSSO id is not sent and has no answer. Does nothing while VENTSSO_RECONCILE_LIVE=false.
 */
final class VentSsoAccountCheck implements SsoAccountCheck
{
    private const SCOPE = 'admin:users:exists';

    public function __construct(private readonly Http $http, private readonly Cache $cache) {}

    public function existsMany(array $subs): ?array
    {
        if (! config('venttask.live_flags.ventsso_reconcile')) {
            return null;
        }
        if (count($subs) > self::MAX_BATCH) {
            throw new InvalidArgumentException('At most '.self::MAX_BATCH.' accounts per question.');
        }
        $answers = [];
        $ids = [];
        foreach ($subs as $sub) {
            $answers[$sub] = null;
            if (preg_match('/^[1-9][0-9]{0,18}$/', $sub) === 1) {
                $ids[] = $sub;
            }
        }
        if ($ids === []) {
            return $answers;
        }
        $base = rtrim((string) config('venttask.ventsso.base_url'), '/');
        try {
            $response = $this->http->withToken($this->token($base))->acceptJson()->timeout(15)
                ->post($base.'/api/admin/v1/users/exists', ['ids' => array_map('intval', $ids)]);
        } catch (Throwable $e) {
            Log::warning('identity.reconcile_unavailable', ['event' => 'identity.reconcile_unavailable', 'count' => count($ids), 'error' => $e::class]);

            return null;
        }
        $data = $response->status() === 200 ? $response->json('data') : null;
        if (! is_array($data)) {
            Log::warning('identity.reconcile_unusable_answer', ['event' => 'identity.reconcile_unusable_answer', 'status' => $response->status()]);

            return null;
        }
        foreach ($ids as $id) {
            if (! is_bool($data[$id] ?? null)) {
                // A missing or non-boolean answer: the whole batch is suspect.
                Log::warning('identity.reconcile_unusable_answer', ['event' => 'identity.reconcile_unusable_answer', 'status' => 200]);

                return null;
            }
            $answers[$id] = $data[$id];
        }

        return $answers;
    }

    private function token(string $base): string
    {
        return $this->cache->remember('ventsso-admin-token:'.self::SCOPE, 600, function () use ($base): string {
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
    }
}
