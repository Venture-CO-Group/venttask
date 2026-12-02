<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * Figma 167:26622: expired and revoked keys stay 30 days, then api-tokens:prune deletes them. The
 * command runs on the owner connection across workspaces, so this test commits its own rows and
 * cleans them up — no DatabaseTransactions.
 */
it('deletes keys revoked or expired more than 30 days ago, and keeps the rest', function () {
    $this->travelTo(new DateTimeImmutable('2026-12-02 10:00:00 UTC'));
    $t = Api::team('Prune');
    $owner = DB::connection('pgsql_owner');
    $row = fn (string $name, array $extra) => [
        'id' => $id = (string) Str::ulid(), 'workspace_id' => $t['ws']['id'], 'owner_sub' => $t['member'], 'name' => $name,
        'prefix' => 'vtk_'.substr($id, -4), 'token_hash' => hash('sha256', $id), 'scopes' => '["read"]',
        'expires_at' => now()->addDays(10), 'revoked_at' => null, 'revoked_by' => null, 'created_at' => now()->subDays(100), 'updated_at' => now(), ...$extra,
    ];
    $rows = [
        'old revoked' => $row('old revoked', ['revoked_at' => now()->subDays(31), 'revoked_by' => $t['member']]),
        'old expired' => $row('old expired', ['expires_at' => now()->subDays(31)]),
        'new revoked' => $row('new revoked', ['revoked_at' => now()->subDays(29), 'revoked_by' => 'system']),
        'new expired' => $row('new expired', ['expires_at' => now()->subDays(29)]),
        'live' => $row('live', []),
    ];
    try {
        $owner->table('api_tokens')->insert(array_values($rows));
        $this->artisan('api-tokens:prune')->assertSuccessful();

        expect($owner->table('api_tokens')->where('workspace_id', $t['ws']['id'])->orderBy('name')->pluck('name')->all())
            ->toBe(['live', 'new expired', 'new revoked']);
    } finally {
        $owner->table('api_tokens')->where('workspace_id', $t['ws']['id'])->delete();
    }
});
