<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Jobs;

use App\Modules\Export\Application\Actions\ProjectExports;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** M6.10 extra 4: a large project export, built in the background (Horizon). */
final class BuildProjectExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public const TIMEOUT = 880;

    public int $timeout = self::TIMEOUT;

    public function __construct(public readonly string $workspaceId, public readonly string $exportId)
    {
        $this->onQueue('import');
    }

    public function handle(ProjectExports $exports): void
    {
        $exports->build($this->workspaceId, $this->exportId);
    }

    /** Closing re-review: a worker that died or timed out leaves no run `queued` / `running` for ever. */
    public function failed(?Throwable $e): void
    {
        app(ProjectExports::class)->abandon($this->workspaceId, $this->exportId);
    }
}
