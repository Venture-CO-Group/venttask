<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Jobs;

use App\Modules\Files\Application\Actions\CloudDriveConnections;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** M6.8 G1: once the Undo of a disconnect has passed, the grant is revoked at Google and the row goes. Only the row id travels. */
final class FinishCloudDriveDisconnect implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $connectionId)
    {
        $this->onQueue('files');
    }

    public function handle(CloudDriveConnections $connections): void
    {
        $connections->finishDisconnect($this->connectionId);
    }
}
