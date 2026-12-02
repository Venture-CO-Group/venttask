<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * M7.9 (security review S2): a regenerated or turned-off public board link stays ten minutes for its
 * Undo, then boards:prune deletes it with its sealed token copy — the live link stays. It runs as the
 * owner role, so this test commits its rows and cleans up.
 */
it('deletes revoked links past the Undo window and keeps the live one and fresh revocations', function () {
    $t = Api::team();
    $owner = DB::connection('pgsql_owner');
    $project = (string) Str::ulid();
    $owner->table('projects')->insert(['id' => $project, 'workspace_id' => $t['ws']['id'], 'name' => 'Prune probe', 'created_by' => $t['owner'], 'created_at' => now(), 'updated_at' => now()]);
    $row = fn (?DateTimeInterface $revoked) => [
        'id' => (string) Str::ulid(), 'workspace_id' => $t['ws']['id'], 'project_id' => $project, 'token_hash' => hash('sha256', Str::random(43)),
        'token_encrypted' => 'sealed', 'created_by' => $t['owner'], 'revoked_at' => $revoked, 'created_at' => now(), 'updated_at' => now(),
    ];
    $live = $row(null);
    $fresh = $row(now()->subMinutes(5));
    $old = $row(now()->subMinutes(11));
    $owner->table('public_board_links')->insert([$live, $fresh, $old]);

    try {
        Artisan::call('boards:prune');
        expect($owner->table('public_board_links')->where('project_id', $project)->orderBy('id')->pluck('id')->all())->toEqualCanonicalizing([$live['id'], $fresh['id']]);
    } finally {
        $owner->table('public_board_links')->where('project_id', $project)->delete();
        $owner->table('projects')->where('id', $project)->delete();
    }
});

it('is scheduled hourly', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'boards:prune'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('0 * * * *');
});
