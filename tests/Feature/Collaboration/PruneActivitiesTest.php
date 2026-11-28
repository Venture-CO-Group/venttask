<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * Retention (spec 18, H33): activity lines go after 24 months. activities:prune runs as the owner
 * role, so this test commits its rows and cleans up.
 */
it('deletes activity lines older than 24 months and keeps newer ones', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $task = $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Old story'], Api::key())->assertCreated()->json('data.id');
    $owner = DB::connection('pgsql_owner');
    $row = fn ($at) => ['workspace_id' => $t['ws']['id'], 'id' => (string) Str::ulid(), 'task_id' => $task, 'actor_sub' => $t['owner'], 'kind' => 'renamed', 'data' => '{}', 'created_at' => $at];
    $owner->table('activities')->insert([$row(now()->subMonths(25)), $row(now()->subMonths(23))]);

    try {
        Artisan::call('activities:prune');
        expect($owner->table('activities')->where('task_id', $task)->where('created_at', '<', now()->subMonths(24))->count())->toBe(0)
            ->and($owner->table('activities')->where('task_id', $task)->where('kind', 'renamed')->count())->toBe(1);
    } finally {
        $owner->table('activities')->where('workspace_id', $t['ws']['id'])->delete();
    }
});
