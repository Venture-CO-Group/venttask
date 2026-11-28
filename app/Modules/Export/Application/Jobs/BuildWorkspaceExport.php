<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Jobs;

use App\Modules\Export\Application\Actions\WorkspaceExports;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class BuildWorkspaceExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 880;

    public function __construct(public readonly string $workspaceId, public readonly string $exportId)
    {
        $this->onQueue('import');
    }

    public function handle(WorkspaceExports $exports): void
    {
        $exports->build($this->workspaceId, $this->exportId);
    }
}
