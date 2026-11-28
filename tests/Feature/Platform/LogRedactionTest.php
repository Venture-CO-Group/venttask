<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * M5.6 security S3: a failed query reaches the log without its bound values or PostgreSQL's DETAIL
 * (task titles, e-mail addresses) — on every channel, through report() and through Log::error().
 */
it('logs a failed query without the personal data it carried', function () {
    $file = storage_path('logs/redaction-'.bin2hex(random_bytes(4)).'.log');
    config(['logging.channels.single.path' => $file, 'logging.default' => 'single']);
    Log::forgetChannel('single');

    try {
        DB::select('select * from no_such_table where email = ?', ['kata.private@example.test']);
    } catch (QueryException $e) {
        report($e);
        Log::error('outbox delivery failed', ['exception' => new RuntimeException('wrapped', 0, $e), 'event_id' => 'E1']);
    }

    $log = (string) file_get_contents($file);
    @unlink($file);
    expect($log)->not->toContain('kata.private@example.test')
        ->toContain('bindings redacted')
        ->toContain('select * from no_such_table where email = ?')
        ->toContain('outbox delivery failed')
        ->toContain('E1');
});
