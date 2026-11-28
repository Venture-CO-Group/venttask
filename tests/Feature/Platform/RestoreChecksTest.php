<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

/*
 * M5.6: the invariants the weekly restore test runs on a restored dump (deploy/restore-checks/
 * venttask.sql, run by venture-infra's restore-test-pg.sh) hold on a real schema with real rows —
 * and a broken restore is caught.
 */

uses(DatabaseTransactions::class);

/**
 * Runs every statement of the check file on the given connection (unnamed columns: by position).
 *
 * @return array<string, array{ok: bool, detail: string}>
 */
function restoreChecks(string $connection = 'pgsql_owner'): array
{
    $sql = (string) file_get_contents(base_path('deploy/restore-checks/venttask.sql'));
    $statements = array_filter(array_map('trim', preg_split('/;\s*$/m', (string) preg_replace('/^--.*$/m', '', $sql)) ?: []));
    $results = [];
    foreach ($statements as $statement) {
        $row = DB::connection($connection)->getPdo()->query($statement)?->fetch(PDO::FETCH_NUM);
        [$label, $ok, $detail] = is_array($row) ? $row : ['', false, ''];
        $results[(string) $label] = ['ok' => (bool) $ok, 'detail' => (string) $detail];
    }

    return $results;
}

it('passes on the schema as migrated, with a workspace full of data', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => 'Restore'], Api::key())->assertCreated()->json('data.id');
    $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Survives', 'project_id' => $project], Api::key())->assertCreated();

    // The rows written here are not committed: read them in the same transaction, inside the
    // workspace's scope (the restore container's superuser reads every workspace at once).
    $checks = Api::inScope($t['ws'], $t['owner'], fn () => restoreChecks(DB::getDefaultConnection()));
    expect(Api::inScope($t['ws'], $t['owner'], fn () => DB::table('project_tasks')->count()))->toBeGreaterThan(0);

    expect($checks)->toHaveCount(12);
    foreach ($checks as $label => $check) {
        expect($check['ok'])->toBeTrue("{$label}: {$check['detail']}");
    }
});

it('fails when a restore lost row level security on a tenant table', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();
    try {
        $owner->statement('ALTER TABLE tasks DISABLE ROW LEVEL SECURITY');
        expect(restoreChecks()['row level security on every tenant table'])->toMatchArray(['ok' => false])
            ->and(restoreChecks()['row level security on every tenant table']['detail'])->toContain('tasks');
    } finally {
        $owner->rollBack();
    }
});
