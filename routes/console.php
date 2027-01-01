<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Transactional outbox (M0.6): committed domain events reach their listeners within a minute.
Schedule::command('outbox:drain')->everyMinute()->withoutOverlapping()->onOneServer();

// Retention of idempotency keys, undo tokens, delivered outbox rows, consumer markers (spec 18).
Schedule::command('platform:prune')->dailyAt('03:30')->onOneServer();

// The trash keeps deleted tasks and projects 30 days (spec 8.5).
// The bytes of files gone for good go first, before their tasks are purged (spec 9, 15.2).
Schedule::command('files:purge')->dailyAt('03:40')->onOneServer();
Schedule::command('files:purge --form-uploads')->everyFiveMinutes()->withoutOverlapping()->onOneServer(); // final M6 review S1
// M6.12 (spec 18): workspaces deleted more than 30 days ago: rows, files and search documents erased.
Schedule::command('workspaces:purge-deleted')->dailyAt('03:35')->withoutOverlapping()->onOneServer();
Schedule::command('tasks:purge-trash')->dailyAt('03:45')->onOneServer();
Schedule::command('tasks:check-assignees')->dailyAt('03:46')->onOneServer(); // M7.2a (ADR-0027): the list ↔ assignee_sub invariant
Schedule::command('forms:prune')->dailyAt('03:47')->onOneServer(); // M6.6 E3: submitter data after 12 months
Schedule::command('boards:prune')->hourly()->onOneServer(); // M7.9: revoked public board links (and their sealed tokens) after the Undo window
Schedule::command('assistant:prune')->dailyAt('03:48')->onOneServer(); // M6.9: AI request rows after 13 months
Schedule::command('exports:expire')->dailyAt('03:50')->onOneServer();
Schedule::command('imports:prune')->dailyAt('03:55')->onOneServer(); // GDPR: sources, logs, idle drafts
Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:57')->onOneServer(); // a failed job's exception can hold personal data: a week
Schedule::command('imports:forget-tokens')->hourly()->onOneServer(); // ADR-0010: no token waits more than a day
// spec 10: notification e-mails through ventMail every minute; the summaries every half hour (M6.10: 30-minute send times).
Schedule::command('notifications:send')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('notifications:send --digests')->everyThirtyMinutes()->withoutOverlapping()->onOneServer();
// spec 10: due tomorrow / today / overdue, for assignees.
Schedule::command('notifications:due')->hourly()->withoutOverlapping()->onOneServer(); // each assignee's own morning
// spec 23.2 T8: task reminders (and the automatic ones before the due date) every minute.
Schedule::command('notifications:reminders')->everyMinute()->withoutOverlapping()->onOneServer();
// M6.7 E5: browser pushes every minute (the Null driver until WEB_PUSH_LIVE, HUMAN-QUEUE H39).
Schedule::command('notifications:push')->everyMinute()->withoutOverlapping()->onOneServer();
// M6.3 N6: Monday morning, the project admins without a status update this week.
Schedule::command('notifications:status-reminders')->weeklyOn(1, '07:00')->withoutOverlapping()->onOneServer();
// Files that could not be scanned (ventSec unreachable) are tried again (spec 9).
Schedule::command('files:rescan')->hourly()->onOneServer();
// A deleted comment keeps its place, not its words: 30 days (spec 15.2).
Schedule::command('comments:purge')->dailyAt('03:50')->onOneServer();
// M6.13 (H57 7): a deleted project doc page waits 30 days in the project's doc trash, then goes with its versions.
Schedule::command('docs:purge')->dailyAt('03:52')->onOneServer();
// M7.6 (ADR-0020): expired and revoked API keys stay listed 30 days, then go.
Schedule::command('api-tokens:prune')->dailyAt('03:53')->onOneServer();
// M7.10 (ADR-0024): CRDT retention — dead epochs and purged tasks' rows on this run, snapshot-covered updates after 7 days.
Schedule::command('crdt:prune')->dailyAt('03:54')->withoutOverlapping()->onOneServer();
// M7.7 (ADR-0021): due webhook deliveries every minute; payloads after 7 days, log rows after 30, sweeps.
Schedule::command('webhooks:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('webhooks:prune')->dailyAt('03:55')->onOneServer();
// M7.8 (ADR-0022): due-date automation rules and lost runs every 15 minutes; runs older than 30 days nightly.
Schedule::command('automations:due')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('automations:prune')->dailyAt('03:56')->onOneServer();
Schedule::command('notifications:prune')->dailyAt('04:00')->onOneServer(); // spec 18: 90 days
Schedule::command('accounts:erase-pending')->everyMinute()->withoutOverlapping()->onOneServer(); // spec 18: ventSSO erasures
Schedule::command('accounts:reconcile')->dailyAt('02:15')->withoutOverlapping()->onOneServer(); // M6.13 (H19): a missed user.deleted
Schedule::command('activities:prune')->dailyAt('04:05')->onOneServer(); // spec 18: 24 months
// ADR-0004: lists whose position keys grew too long are renumbered, order kept (M3.8).
Schedule::command('positions:rekey')->weeklyOn(0, '04:30')->withoutOverlapping()->onOneServer();
// M6.10 (Figma 161:26638): Google Drive waiting for a Google Workspace admin — checked every 15 minutes.
Schedule::command('integrations:check-google')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
