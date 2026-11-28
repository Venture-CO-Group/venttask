<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Retention (spec 18, M5.6 security S6): notifications and their deliveries go after 90 days.
 * notifications:prune runs as the owner role, so this test commits its own rows and cleans up.
 */
it('deletes notifications and deliveries older than 90 days, and keeps newer ones', function () {
    $owner = DB::connection('pgsql_owner');
    $ws = (string) Str::ulid();
    $owner->table('workspaces')->insert(['id' => $ws, 'org_id' => 'prune-'.Str::lower(Str::random(8)), 'slug' => 'prune-'.Str::lower(Str::random(8)), 'name' => 'Prune']);
    $row = fn (string $id, $at) => ['workspace_id' => $ws, 'id' => $id, 'sub' => 'sub-prune', 'kind' => 'assigned', 'dedupe_key' => $id, 'created_at' => $at];
    [$old, $fresh] = [(string) Str::ulid(), (string) Str::ulid()];
    $owner->table('notifications')->insert([$row($old, now()->subDays(91)), $row($fresh, now()->subDays(89))]);
    $owner->table('notification_deliveries')->insert([
        'workspace_id' => $ws, 'id' => (string) Str::ulid(), 'notification_id' => $old, 'sub' => 'sub-prune', 'channel' => 'email',
        'status' => 'sent', 'dedupe_key' => 'd-'.$old, 'available_at' => now()->subDays(91), 'created_at' => now()->subDays(91),
    ]);

    try {
        Artisan::call('notifications:prune');

        expect($owner->table('notifications')->where('workspace_id', $ws)->pluck('id')->map(fn ($id) => trim((string) $id))->all())->toBe([$fresh])
            ->and($owner->table('notification_deliveries')->where('workspace_id', $ws)->count())->toBe(0);
    } finally {
        $owner->table('notification_deliveries')->where('workspace_id', $ws)->delete();
        $owner->table('notifications')->where('workspace_id', $ws)->delete();
        $owner->table('workspaces')->where('id', $ws)->delete();
    }
});
