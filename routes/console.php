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
