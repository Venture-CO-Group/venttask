<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Application\Actions\NotifyDueTasks;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily: due tomorrow, due today, overdue since yesterday (spec 10). */
final class NotifyDueTasksCommand extends Command
{
    protected $signature = 'notifications:due';

    protected $description = 'Tell assignees about tasks due tomorrow, today, or overdue';

    public function handle(NotifyDueTasks $due): int
    {
        $this->line('notified '.$due->run(DB::connection('pgsql_owner'), new DateTimeImmutable('today')));

        return self::SUCCESS;
    }
}
