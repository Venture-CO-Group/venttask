<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Jobs;

use App\Modules\Import\Application\Actions\AsanaConnection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Spec 11.1 B: one chosen Asana project is read through the API into a snapshot in the run's
 * storage, then recognised like an uploaded export — the rest of the wizard is the same.
 */
final class FetchAsanaProject implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 880;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $workspaceId, public readonly string $runId, public readonly string $sourceId)
    {
        $this->onQueue('import');
    }

    public function handle(AsanaConnection $asana): void
    {
        $asana->fetch($this->workspaceId, $this->runId, $this->sourceId);
    }

    public function failed(): void
    {
        app(AsanaConnection::class)->fetchFailed($this->workspaceId, $this->sourceId);
    }
}
