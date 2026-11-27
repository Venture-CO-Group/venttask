<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Actions;

use App\Modules\Projects\Application\Queries\ProjectSearchDocuments;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use App\Modules\Search\Domain\Fold;
use App\Modules\Tasks\Application\Queries\TaskSearchDocuments;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * Brings the index up to date with the database for a few tasks / projects of one workspace: what
 * may still be found is written again (words and who may find it), the rest removed. Idempotent —
 * running it twice, or late, gives the same index.
 */
final class IndexDocuments
{
    public const ACTOR = 'system:search';

    private const CHUNK = 500;

    public function __construct(
        private readonly SearchIndex $index,
        private readonly WorkspaceScope $scope,
        private readonly TaskSearchDocuments $tasks,
        private readonly ProjectSearchDocuments $projects,
    ) {}

    /**
     * @param  list<string>  $taskIds
     * @param  list<string>  $projectIds
     */
    public function handle(string $workspaceId, array $taskIds = [], array $projectIds = [], ?string $treeOf = null, ?string $tasksOfProject = null): void
    {
        $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($taskIds, $projectIds, $treeOf, $tasksOfProject): void {
            if ($treeOf !== null) {
                $taskIds = [...$taskIds, ...$this->tasks->treeOf($treeOf)];
            }
            if ($tasksOfProject !== null) {
                $taskIds = [...$taskIds, ...$this->tasks->inProject($tasksOfProject)];
            }
            foreach (array_chunk(array_values(array_unique($taskIds)), self::CHUNK) as $chunk) {
                $result = $this->tasks->forIds($chunk);
                $this->index->upsert(SearchIndex::TASKS, self::folded($result['documents'], ['title', 'text']));
                $this->index->delete(SearchIndex::TASKS, $result['gone']);
            }
            foreach (array_chunk(array_values(array_unique($projectIds)), self::CHUNK) as $chunk) {
                $result = $this->projects->forIds($chunk);
                $this->index->upsert(SearchIndex::PROJECTS, self::folded($result['documents'], ['title']));
                $this->index->delete(SearchIndex::PROJECTS, $result['gone']);
            }
        });
    }

    /** Every task and project of the workspace (search:reindex). @return int documents written */
    public function workspace(string $workspaceId): int
    {
        $count = 0;
        foreach (['projects' => $this->projects, 'tasks' => $this->tasks] as $kind => $source) {
            $after = null;
            do {
                $ids = $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), fn (): array => $source->page($workspaceId, $after, self::CHUNK));
                $kind === 'tasks' ? $this->handle($workspaceId, taskIds: $ids) : $this->handle($workspaceId, projectIds: $ids);
                $count += count($ids);
                $after = $ids === [] ? null : end($ids);
            } while (count($ids) === self::CHUNK);
        }

        return $count;
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     */
    private static function folded(array $documents, array $fields): array
    {
        return array_map(fn (array $d): array => [...$d, 'folded' => Fold::text(implode(' ', array_map(fn (string $f): string => (string) ($d[$f] ?? ''), $fields)))], $documents);
    }
}
