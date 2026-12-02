<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure;

use App\Modules\Search\Domain\Contracts\SearchIndex;

/** No search engine (tests, or where Meilisearch is off): nothing is indexed, nothing is found. */
final class NullSearchIndex implements SearchIndex
{
    public function configure(): void {}

    public function upsert(string $index, array $documents): void {}

    public function delete(string $index, array $ids): void {}

    public function deleteWorkspace(string $workspaceId): void {}

    public function search(string $sub, array $roles, string $query, int $limit): array
    {
        return ['tasks' => [], 'projects' => [], 'docs' => []];
    }
}
