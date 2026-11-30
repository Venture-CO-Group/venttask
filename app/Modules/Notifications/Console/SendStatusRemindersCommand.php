<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Application\Actions\SendStatusReminders;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Weekly: ask project admins for a status update (spec 23.3 N6). */
final class SendStatusRemindersCommand extends Command
{
    protected $signature = 'notifications:status-reminders';

    protected $description = 'Remind project admins to post a weekly status update';

    public function handle(SendStatusReminders $reminders): int
    {
        $this->line('reminded '.$reminders->run(DB::connection('pgsql_owner'), new DateTimeImmutable('now')));

        return self::SUCCESS;
    }
}
