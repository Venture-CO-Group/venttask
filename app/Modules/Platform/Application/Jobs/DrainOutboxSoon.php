<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Jobs;

use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Drains the outbox right after a commit (spec 10: Inbox within 3 s), instead of waiting for the
 * minute's scheduled drain — which stays as the safety net. A burst of commits queues one drain.
 */
final class DrainOutboxSoon implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 10;

    public function __construct()
    {
        $this->onQueue('notify');
    }

    public function handle(DrainOutbox $drain): void
    {
        $drain->handle(200);
    }
}
