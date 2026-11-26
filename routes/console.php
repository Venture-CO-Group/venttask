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
