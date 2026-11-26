<?php

declare(strict_types=1);

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Console\Command;

final class DrainOutboxCommand extends Command
{
    protected $signature = 'outbox:drain {--limit=100}';

    protected $description = 'Deliver committed outbox events to their listeners (at least once)';

    public function handle(DrainOutbox $drain): int
    {
        $delivered = $drain->handle(max(1, (int) $this->option('limit')));
        $this->info("outbox: {$delivered} delivered");

        return self::SUCCESS;
    }
}
