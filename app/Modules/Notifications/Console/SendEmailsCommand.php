<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Application\Actions\SendDigests;
use App\Modules\Notifications\Application\Actions\SendNotificationEmails;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Every minute: due notification e-mails; with --digests (every 30 minutes): the summaries (spec 10). */
final class SendEmailsCommand extends Command
{
    protected $signature = 'notifications:send {--digests : send the summaries due this half hour instead}';

    protected $description = 'Send due notification e-mails (and daily digests) through ventMail';

    public function handle(SendNotificationEmails $emails, SendDigests $digests): int
    {
        $now = new DateTimeImmutable('now');
        // Two schedules, two mutexes: the hourly run sends only digests, never the same e-mails twice.
        $this->option('digests')
            ? $this->line('digests '.$digests->run(DB::connection('pgsql_owner'), $now))
            : $this->line('e-mails '.$emails->run(DB::connection('pgsql_owner'), $now));

        return self::SUCCESS;
    }
}
