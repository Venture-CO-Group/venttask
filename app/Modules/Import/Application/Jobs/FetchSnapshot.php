<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Jobs;

use App\Modules\Import\Application\Actions\ApiConnection;
use App\Modules\Import\Domain\ImportRefused;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Spec 11.1 B, ADR-0028: one chosen project or board is read through the service's API into a
 * snapshot in the run's storage, then recognised like an uploaded export. A workspace reads one at a
 * time: the queue is everybody's. Waiting for its turn is not a try; three errors are.
 */
abstract class FetchSnapshot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** What another try a minute later would not change. */
    private const FINAL = ['import_token_rejected', 'import_monday_daily_limit', 'import_monday_token_rejected', 'import_monday_too_complex', 'import_too_large'];

    private const MAX_STARTS = 3;

    public int $maxExceptions = 3;

    public int $timeout = 880;

    public bool $failOnTimeout = true;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $workspaceId, public readonly string $runId, public readonly string $sourceId)
    {
        $this->onQueue('import');
    }

    abstract protected function connection(): ApiConnection;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(12);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("import-fetch:{$this->workspaceId}"))->shared()->releaseAfter(20)->expireAfter(900)];
    }

    public function handle(): void
    {
        // A worker that was killed (out of memory) leaves no exception to count, and waiting for the lock counts as an
        // attempt: so the real starts are counted here.
        $starts = "import-fetch-starts:{$this->sourceId}";
        Cache::add($starts, 0, now()->addDay());
        if (Cache::increment($starts) > self::MAX_STARTS) {
            $this->fail(new RuntimeException('The snapshot could not be read.'));

            return;
        }
        try {
            $this->connection()->fetch($this->workspaceId, $this->runId, $this->sourceId);
        } catch (ImportRefused $e) {
            if (! in_array($e->errorCode(), self::FINAL, true)) {
                throw $e;
            }
            $this->fail($e);
        }
    }

    public function failed(?Throwable $why): void
    {
        $this->connection()->fetchFailed($this->workspaceId, $this->sourceId, $why);
    }
}
