<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Jobs;

use App\Modules\Import\Application\Actions\MondayConnection;
use App\Modules\Import\Domain\ImportRefused;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** ADR-0028: one chosen monday.com board is read into a snapshot in the run's storage, then recognised like a file. */
final class FetchMondayBoard implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** What another try a minute later would not change. */
    private const FINAL = ['import_monday_daily_limit', 'import_monday_token_rejected', 'import_monday_too_complex', 'import_too_large'];

    public int $tries = 3;

    public int $timeout = 880;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $workspaceId, public readonly string $runId, public readonly string $sourceId)
    {
        $this->onQueue('import');
    }

    public function handle(MondayConnection $monday): void
    {
        try {
            $monday->fetch($this->workspaceId, $this->runId, $this->sourceId);
        } catch (ImportRefused $e) {
            if (! in_array($e->errorCode(), self::FINAL, true)) {
                throw $e;
            }
            $this->fail($e);
        }
    }

    public function failed(?Throwable $why): void
    {
        app(MondayConnection::class)->fetchFailed($this->workspaceId, $this->sourceId, $why);
    }
}
