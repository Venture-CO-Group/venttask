<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Health;

use App\Modules\Platform\Domain\Contracts\DependencyProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

final class LiveDependencyProbe implements DependencyProbe
{
    public function database(): bool
    {
        return $this->attempt(static fn (): mixed => DB::select('select 1'));
    }

    public function redis(): bool
    {
        return $this->attempt(static fn (): mixed => Redis::connection()->ping());
    }

    public function search(): ?bool
    {
        if (config('scout.driver') !== 'meilisearch') {
            return null;
        }

        try {
            // Meilisearch's own /health needs no key: {"status":"available"}.
            $response = Http::timeout(2)->connectTimeout(2)
                ->get(rtrim((string) config('scout.meilisearch.host'), '/').'/health');

            return $response->successful() && $response->json('status') === 'available';
        } catch (Throwable) {
            return false;
        }
    }

    public function queue(): ?bool
    {
        if (config('queue.default') !== 'redis') {
            return null;
        }

        try {
            // A running Horizon keeps its master supervisor registered in Redis.
            return app(MasterSupervisorRepository::class)->all() !== [];
        } catch (Throwable) {
            return false;
        }
    }

    private function attempt(callable $probe): bool
    {
        try {
            $probe();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
