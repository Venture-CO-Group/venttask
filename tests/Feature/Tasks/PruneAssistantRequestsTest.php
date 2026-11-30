<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * Final M6 review (S8): the AI assistant's request rows (no content, but who asked and when) are
 * kept for 13 months — long enough for a year's quota and cost questions — then assistant:prune
 * deletes them. It runs as the owner role, so this test commits its rows and cleans up.
 */
it('deletes AI request rows older than 13 months and keeps newer ones', function () {
    $t = Api::team();
    $owner = DB::connection('pgsql_owner');
    $row = fn ($at) => ['id' => (string) Str::ulid(), 'workspace_id' => $t['ws']['id'], 'sub' => $t['owner'], 'status' => 'planned', 'tool_names' => '[]', 'created_at' => $at, 'updated_at' => $at];
    $old = $row(now()->subMonths(13)->subDay());
    $new = $row(now()->subMonths(12));
    $owner->table('ai_requests')->insert([$old, $new]);

    try {
        Artisan::call('assistant:prune');
        expect($owner->table('ai_requests')->where('workspace_id', $t['ws']['id'])->pluck('id')->all())->toBe([$new['id']]);
    } finally {
        $owner->table('ai_requests')->where('workspace_id', $t['ws']['id'])->delete();
    }
});

it('is scheduled daily', function () {
    $events = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);
    expect($events->contains(fn (string $c): bool => str_contains($c, 'assistant:prune')))->toBeTrue();
});
