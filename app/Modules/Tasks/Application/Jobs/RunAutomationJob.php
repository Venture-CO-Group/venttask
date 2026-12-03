<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Jobs;

use App\Modules\Tasks\Application\Actions\RunAutomation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One automation run on its own Horizon queue (`automations`, ADR-0022): a storm of rules never holds
 * up the app's jobs. It carries ids only; the run row is the state (automations:due picks up a run
 * whose job was lost).
 */
final class RunAutomationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly string $workspaceId, public readonly string $runId)
    {
        $this->onQueue('automations');
    }

    public function handle(RunAutomation $run): void
    {
        $run->handle($this->workspaceId, $this->runId);
    }
}
