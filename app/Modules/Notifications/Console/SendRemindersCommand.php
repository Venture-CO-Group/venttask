<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Application\Actions\SendTaskReminders;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Every minute: the task reminders whose moment came (spec 23.2 T8). */
final class SendRemindersCommand extends Command
{
    protected $signature = 'notifications:reminders';

    protected $description = 'Tell people about their task reminders whose moment came';

    public function handle(SendTaskReminders $reminders): int
    {
        $this->line('reminded '.$reminders->run(DB::connection('pgsql_owner'), new DateTimeImmutable('now')));

        return self::SUCCESS;
    }
}
