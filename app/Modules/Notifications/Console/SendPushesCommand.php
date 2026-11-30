<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Application\Actions\SendPushes;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** M6.7 E5: every minute, the browser pushes that are due (quiet hours, work days and focus kept). */
final class SendPushesCommand extends Command
{
    protected $signature = 'notifications:push';

    protected $description = 'Wake the browsers that have notifications due (Web Push)';

    public function handle(SendPushes $pushes): int
    {
        $this->line('pushes '.$pushes->run(DB::connection('pgsql_owner'), new DateTimeImmutable('now')));

        return self::SUCCESS;
    }
}
