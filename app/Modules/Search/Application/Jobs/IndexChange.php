<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Jobs;

use App\Modules\Search\Application\Actions\IndexDocuments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One change to carry into the index, on the `search` queue (retried: indexing is idempotent). */
final class IndexChange implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120, 600];

    public function __construct(
        public readonly string $workspaceId,
        public readonly ?string $treeOf = null,
        public readonly ?string $projectId = null,
        public readonly ?string $taskId = null,
        /** @var list<string> */
        public readonly array $docIds = [],
        /** @var list<string> */
        public readonly array $postIds = [],
    ) {
        $this->onQueue('search');
    }

    public function handle(IndexDocuments $index): void
    {
        $index->handle(
            $this->workspaceId,
            taskIds: $this->taskId !== null ? [$this->taskId] : [],
            projectIds: $this->projectId !== null ? [$this->projectId] : [],
            treeOf: $this->treeOf,
            tasksOfProject: $this->projectId,
            docIds: $this->docIds,
            postIds: $this->postIds,
        );
    }
}
