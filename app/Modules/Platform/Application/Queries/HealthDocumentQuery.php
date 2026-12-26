<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Queries;

use App\Modules\Platform\Domain\Contracts\DependencyProbe;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * GET /health — the unified Venture health document (application/health+json, read by ventHub):
 *
 *   {"status":"pass|warn|fail","version":"<release tag>|null","checks":{"<component>":[{"status","componentType"}]}}
 *
 * `fail` (503) only when the database or Redis is down: tasks cannot be read or written without them. Search
 * (Meilisearch) and the queue workers (Horizon) failing is `warn`: the boards still work.
 * Cached for ~10 s; if the cache itself (Redis) is down, computed fresh.
 */
final readonly class HealthDocumentQuery
{
    public const CACHE_KEY = 'platform:health:document';

    public const CACHE_SECONDS = 10;

    public function __construct(private DependencyProbe $probe) {}

    /**
     * @return array{status: 'pass'|'warn'|'fail', version: string|null, checks: array<string, list<array{status: string, componentType: string}>>}
     */
    public function __invoke(): array
    {
        try {
            /** @var array{status: 'pass'|'warn'|'fail', version: string|null, checks: array<string, list<array{status: string, componentType: string}>>} */
            return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->build());
        } catch (Throwable) {
            return $this->build();
        }
    }

    /**
     * @return array{status: 'pass'|'warn'|'fail', version: string|null, checks: array<string, list<array{status: string, componentType: string}>>}
     */
    private function build(): array
    {
        $database = $this->probe->database();
        $redis = $this->probe->redis();

        $checks = [
            'database' => [['status' => $database ? 'pass' : 'fail', 'componentType' => 'datastore']],
            'redis' => [['status' => $redis ? 'pass' : 'fail', 'componentType' => 'datastore']],
        ];

        $search = $this->probe->search();
        if ($search !== null) {
            $checks['search'] = [['status' => $search ? 'pass' : 'warn', 'componentType' => 'datastore']];
        }

        $queue = $this->probe->queue();
        if ($queue !== null) {
            $checks['queue'] = [['status' => $queue ? 'pass' : 'warn', 'componentType' => 'component']];
        }

        $degraded = $search === false || $queue === false;
        $version = config('app.version');

        return [
            'status' => ! $database || ! $redis ? 'fail' : ($degraded ? 'warn' : 'pass'),
            'version' => is_string($version) && $version !== '' ? $version : null,
            'checks' => $checks,
        ];
    }
}
