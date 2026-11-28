<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Jobs;

use App\Modules\Import\Application\Actions\RunImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** The import runs in the background (spec 11.2 step 5): the wizard can be closed meanwhile. */
final class RunImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 880; // below the import supervisor's 900 s (config/horizon.php)

    public function __construct(public readonly string $workspaceId, public readonly string $runId)
    {
        $this->onQueue('import');
    }

    public function handle(RunImport $run): void
    {
        $run->handle($this->workspaceId, $this->runId);
    }
}
