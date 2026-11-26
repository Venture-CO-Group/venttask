<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Platform\Domain\OutboxRequiresTransaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Platform\ProbeHappened;

uses(DatabaseTransactions::class);

require_once __DIR__.'/PrimitivesSupport.php';

beforeEach(function () {
    $this->effects = 0;
    $effects = &$this->effects;
    Event::listen(ProbeHappened::class, function (ProbeHappened $e) use (&$effects): void {
        app(ProcessedEvents::class)->once('probe-consumer', $e->eventId, function () use (&$effects): void {
            $effects++;
        });
    });
});

it('writes the outbox row in the same transaction as the domain change; rollback leaves none', function () {
    try {
        DB::transaction(function (): void {
            app(Outbox::class)->record(ProbeHappened::make('rolled-back'));
            throw new RuntimeException('domain write failed');
        });
    } catch (RuntimeException) {
    }
    expect(DB::table('outbox')->where('payload->label', 'rolled-back')->exists())->toBeFalse();

    DB::transaction(fn () => app(Outbox::class)->record(ProbeHappened::make('kept')));
    expect(DB::table('outbox')->where('payload->label', 'kept')->whereNull('dispatched_at')->exists())->toBeTrue();
});

it('refuses to record outside a transaction', function () {
    // DatabaseTransactions keeps one open; close it for this assertion.
    DB::rollBack();
    try {
        expect(fn () => app(Outbox::class)->record(ProbeHappened::make('loose')))->toThrow(OutboxRequiresTransaction::class);
    } finally {
        DB::beginTransaction();
    }
});

it('drains at least once and consumers apply each event once', function () {
    DB::transaction(fn () => app(Outbox::class)->record(ProbeHappened::make('drain-me')));

    Artisan::call('outbox:drain');
    expect($this->effects)->toBe(1)
        ->and(DB::table('outbox')->where('payload->label', 'drain-me')->whereNotNull('dispatched_at')->exists())->toBeTrue();

    // A crash after dispatch but before marking: the row is delivered again.
    DB::table('outbox')->where('payload->label', 'drain-me')->update(['dispatched_at' => null]);
    Artisan::call('outbox:drain');

    expect($this->effects)->toBe(1);
});

it('retries a failing delivery later with backoff and keeps the error', function () {
    Event::listen(ProbeHappened::class, function (ProbeHappened $e): void {
        if ($e->label === 'explodes') {
            throw new RuntimeException('listener down');
        }
    });
    DB::transaction(fn () => app(Outbox::class)->record(ProbeHappened::make('explodes')));

    Artisan::call('outbox:drain');

    $row = DB::table('outbox')->where('payload->label', 'explodes')->first();
    expect($row->dispatched_at)->toBeNull()
        ->and($row->attempts)->toBe(1)
        ->and($row->last_error)->toBe('RuntimeException (code 0)')
        ->and(strtotime($row->available_at))->toBeGreaterThan(time());
});

it('never instantiates a class from the outbox that is not an OutboxEvent', function () {
    DB::table('outbox')->insert([
        'id' => (string) Str::ulid(), 'event' => SplFileObject::class, 'payload' => json_encode(['filename' => '/etc/passwd']),
        'created_at' => now(), 'available_at' => now(), 'attempts' => 0,
    ]);

    Artisan::call('outbox:drain');

    $row = DB::table('outbox')->where('event', SplFileObject::class)->first();
    expect($row->dispatched_at)->toBeNull()
        ->and($row->attempts)->toBe(1)
        ->and($row->last_error)->toBe('RuntimeException (code 0)');
});

it('stores only the exception class and code as last_error, never the message with bound values', function () {
    Event::listen(ProbeHappened::class, function (ProbeHappened $e): void {
        if ($e->label === 'leaks') {
            throw new RuntimeException('connect to https://user:secret-token@api.example.test failed', 42);
        }
    });
    DB::transaction(fn () => app(Outbox::class)->record(ProbeHappened::make('leaks')));

    Artisan::call('outbox:drain');

    $error = (string) DB::table('outbox')->where('payload->label', 'leaks')->value('last_error');
    expect($error)->toContain('RuntimeException')->not->toContain('secret-token');
});

it('parks an event as failed after the attempt limit instead of retrying forever', function () {
    Event::listen(ProbeHappened::class, function (ProbeHappened $e): void {
        if ($e->label === 'poison') {
            throw new RuntimeException('always');
        }
    });
    DB::transaction(fn () => app(Outbox::class)->record(ProbeHappened::make('poison')));
    DB::table('outbox')->where('payload->label', 'poison')->update(['attempts' => 9]);

    Artisan::call('outbox:drain');

    $row = DB::table('outbox')->where('payload->label', 'poison')->first();
    expect($row->attempts)->toBe(10)->and($row->failed_at)->not->toBeNull();
});

it('isolates rows: a database error in one listener does not undo the deliveries around it', function () {
    Event::listen(ProbeHappened::class, function (ProbeHappened $e): void {
        if ($e->label === 'db-error') {
            DB::select('select * from no_such_table_for_outbox');
        }
    });
    DB::transaction(function (): void {
        app(Outbox::class)->record(ProbeHappened::make('db-error'));
        app(Outbox::class)->record(ProbeHappened::make('after-it'));
    });

    Artisan::call('outbox:drain');

    expect(DB::table('outbox')->where('payload->label', 'after-it')->whereNotNull('dispatched_at')->exists())->toBeTrue()
        ->and(DB::table('outbox')->where('payload->label', 'db-error')->value('attempts'))->toBe(1);
});
