<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure;

use App\Modules\Search\Domain\Contracts\SearchIndex;
use App\Modules\Search\Domain\SearchFilter;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Meilisearch\Client;
use Meilisearch\Contracts\SearchQuery;
use Meilisearch\Exceptions\ApiException;
use RuntimeException;

/**
 * Meilisearch (spec 7.6, ADR-0014). Writes with the admin key; searches only with a short-lived
 * tenant token whose rules filter each index by workspace and visibility (SearchFilter), so the
 * engine itself never answers outside them. Index names carry a prefix (environment / test worker).
 */
final class MeilisearchIndex implements SearchIndex
{
    private const SETTINGS = [
        SearchIndex::TASKS => [
            'searchableAttributes' => ['title', 'text', 'comments', 'folded'],
            'filterableAttributes' => ['workspace_id', 'in_project', 'open', 'readers', 'archived'],
            'displayedAttributes' => ['id', 'workspace_id', 'title', 'projects', 'due_on', 'completed'],
        ],
        SearchIndex::PROJECTS => [
            'searchableAttributes' => ['title', 'folded'],
            'filterableAttributes' => ['workspace_id', 'open', 'readers', 'archived'],
            'displayedAttributes' => ['id', 'workspace_id', 'title', 'color', 'tasks'],
        ],
        SearchIndex::DOCS => [
            'searchableAttributes' => ['title', 'text', 'folded'],
            'filterableAttributes' => ['workspace_id', 'open', 'readers', 'archived'],
            'displayedAttributes' => ['id', 'kind', 'ref_id', 'workspace_id', 'project_id', 'project_name', 'title'],
        ],
    ];

    /** @var list<int> the engine's tasks this process queued (waitForAll, e.g. in tests) */
    private array $pending = [];

    public function __construct(
        private readonly Client $admin,
        private readonly string $host,
        private readonly string $prefix,
        private readonly Cache $cache,
    ) {}

    public function configure(): void
    {
        foreach (self::SETTINGS as $name => $settings) {
            $uid = $this->uid($name);
            $this->remember($this->admin->createIndex($uid, ['primaryKey' => 'id']));
            $this->remember($this->admin->index($uid)->updateSettings($settings));
        }
    }

    public function upsert(string $index, array $documents): void
    {
        if ($documents !== []) {
            $this->remember($this->admin->index($this->uid($index))->addDocuments($documents, 'id'));
        }
    }

    public function delete(string $index, array $ids): void
    {
        if ($ids !== []) {
            $this->remember($this->admin->index($this->uid($index))->deleteDocuments($ids));
        }
    }

    public function deleteWorkspace(string $workspaceId): void
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $workspaceId) !== 1) {
            throw new InvalidArgumentException('Not a workspace id.');
        }
        // Confirmed, not only queued (review S1): the purge must know the documents are gone.
        foreach ([SearchIndex::TASKS, SearchIndex::PROJECTS, SearchIndex::DOCS] as $index) {
            if (! $this->exists($this->uid($index))) {
                continue;
            }
            for ($attempt = 1; ; $attempt++) {
                $task = $this->admin->index($this->uid($index))->deleteDocuments(['filter' => "workspace_id = '{$workspaceId}'"]);
                $done = $this->admin->waitForTask($task['taskUid'], 30000);
                if (($done['status'] ?? null) === 'succeeded') {
                    break;
                }
                if ($attempt >= 3) {
                    throw new RuntimeException("Meilisearch did not delete the workspace's documents from {$index}.");
                }
            }
        }
    }

    public function search(string $sub, array $roles, string $query, int $limit): array
    {
        if ($roles === []) {
            return ['tasks' => [], 'projects' => [], 'docs' => []];
        }
        [$keyUid, $key] = $this->searchKey();
        $token = $this->admin->generateTenantToken($keyUid, [
            $this->uid(SearchIndex::TASKS) => ['filter' => SearchFilter::tasks($sub, $roles)],
            $this->uid(SearchIndex::PROJECTS) => ['filter' => SearchFilter::projects($sub, $roles)],
            // A doc or post is found exactly like its project (rule 2).
            $this->uid(SearchIndex::DOCS) => ['filter' => SearchFilter::projects($sub, $roles)],
        ], ['apiKey' => $key, 'expiresAt' => new \DateTimeImmutable('+1 minute')]);
        $queries = [
            (new SearchQuery)->setIndexUid($this->uid(SearchIndex::TASKS))->setQuery($query)->setFilter(['archived = false'])->setLimit($limit),
            (new SearchQuery)->setIndexUid($this->uid(SearchIndex::PROJECTS))->setQuery($query)->setFilter(['archived = false'])->setLimit($limit),
            (new SearchQuery)->setIndexUid($this->uid(SearchIndex::DOCS))->setQuery($query)->setFilter(['archived = false'])->setLimit($limit),
        ];
        $client = new Client($this->host, $token);
        try {
            $results = $client->multiSearch($queries);
        } catch (ApiException $e) {
            if ($e->errorCode !== 'index_not_found') {
                throw $e;
            }
            // An index added by a later release (M6.6 docs) and a deploy that did not run
            // search:reindex: create the missing one with its settings, then ask again.
            Log::warning('search.index_missing', ['event' => 'search.index_missing']);
            $this->createMissing();
            $results = $client->multiSearch($queries);
        }

        return ['tasks' => $results['results'][0]['hits'] ?? [], 'projects' => $results['results'][1]['hits'] ?? [], 'docs' => $results['results'][2]['hits'] ?? []];
    }

    /**
     * Re-review N-3: only the indexes that do not exist are created (with their settings), the
     * existing ones are left alone; behind a lock, so concurrent searches do not all reconfigure —
     * the ones that waited find the index there and do nothing.
     */
    private function createMissing(): void
    {
        $create = function (): void {
            foreach (self::SETTINGS as $name => $settings) {
                $uid = $this->uid($name);
                if (! $this->exists($uid)) {
                    $this->remember($this->admin->createIndex($uid, ['primaryKey' => 'id']));
                    $this->remember($this->admin->index($uid)->updateSettings($settings));
                }
            }
            $this->waitForAll();
        };
        $store = $this->cache->getStore();
        if ($store instanceof LockProvider) {
            $store->lock('search:meili-create-missing:'.$this->prefix, 60)->block(15, $create);

            return;
        }
        $create();
    }

    private function exists(string $uid): bool
    {
        try {
            $this->admin->getIndex($uid);

            return true;
        } catch (ApiException $e) {
            if ($e->errorCode === 'index_not_found') {
                return false;
            }
            throw $e;
        }
    }

    /** Waits until everything this process queued is applied (tests, re-indexing). */
    public function waitForAll(): void
    {
        if ($this->pending !== []) {
            $this->admin->waitForTasks($this->pending, 30000);
            $this->pending = [];
        }
    }

    private function uid(string $index): string
    {
        return $this->prefix.$index;
    }

    /** @param  mixed  $task */
    private function remember($task): void
    {
        if (is_array($task) && isset($task['taskUid'])) {
            $this->pending[] = (int) $task['taskUid'];
        }
    }

    /**
     * The engine's own search-only key (a tenant token must be signed with one); looked up once an
     * hour with the admin key, never logged.
     *
     * @return array{0: string, 1: string}
     */
    private function searchKey(): array
    {
        /** @var array{0: string, 1: string} $pair */
        $pair = $this->cache->remember('search:meili-search-key', 3600, function (): array {
            foreach ($this->admin->getRawKeys()['results'] ?? [] as $key) {
                if (($key['actions'] ?? []) === ['search'] && ($key['indexes'] ?? []) === ['*'] && ($key['expiresAt'] ?? null) === null) {
                    return [(string) $key['uid'], (string) $key['key']];
                }
            }
            throw new RuntimeException('Meilisearch has no search-only API key');
        });

        return $pair;
    }
}
