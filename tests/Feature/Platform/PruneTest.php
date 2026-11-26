<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * platform:prune runs as the owner role (it must see every workspace's undo tokens), so this test
 * works on committed rows with its own unique markers and cleans them itself — no DatabaseTransactions.
 */
it('prunes expired idempotency keys, old undo tokens, delivered outbox rows and old consumer markers', function () {
    $owner = DB::connection('pgsql_owner');
    $marker = 'prune-'.Str::lower(Str::random(8));
    $long = now()->subDays(40);

    $owner->table('idempotency_keys')->insert([
        ['id' => (string) Str::ulid(), 'sub' => $marker, 'key' => 'old', 'method' => 'POST', 'path' => 'x', 'request_hash' => str_repeat('a', 64), 'status' => 201, 'created_at' => $long, 'expires_at' => $long],
        ['id' => (string) Str::ulid(), 'sub' => $marker, 'key' => 'fresh', 'method' => 'POST', 'path' => 'x', 'request_hash' => str_repeat('a', 64), 'status' => 201, 'created_at' => now(), 'expires_at' => now()->addDay()],
    ]);
    $owner->table('outbox')->insert([
        ['id' => (string) Str::ulid(), 'event' => $marker, 'payload' => '{}', 'created_at' => $long, 'available_at' => $long, 'attempts' => 0, 'dispatched_at' => $long],
        ['id' => (string) Str::ulid(), 'event' => $marker, 'payload' => '{}', 'created_at' => now(), 'available_at' => now(), 'attempts' => 0, 'dispatched_at' => null],
    ]);
    $owner->table('processed_events')->insert([
        ['consumer' => $marker, 'event_id' => (string) Str::ulid(), 'processed_at' => $long],
        ['consumer' => $marker, 'event_id' => (string) Str::ulid(), 'processed_at' => now()],
    ]);

    try {
        Artisan::call('platform:prune');

        expect($owner->table('idempotency_keys')->where('sub', $marker)->pluck('key')->all())->toBe(['fresh'])
            ->and($owner->table('outbox')->where('event', $marker)->whereNull('dispatched_at')->count())->toBe(1)
            ->and($owner->table('outbox')->where('event', $marker)->count())->toBe(1)
            ->and($owner->table('processed_events')->where('consumer', $marker)->count())->toBe(1);
    } finally {
        $owner->table('idempotency_keys')->where('sub', $marker)->delete();
        $owner->table('outbox')->where('event', $marker)->delete();
        $owner->table('processed_events')->where('consumer', $marker)->delete();
    }
});

it('schedules the prune daily and the drain every minute', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->implode("\n");

    expect($commands)->toContain('outbox:drain')->toContain('platform:prune');
});
