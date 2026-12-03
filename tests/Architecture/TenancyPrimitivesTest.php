<?php

declare(strict_types=1);

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\Support\Tenancy;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

it('builds a tenant table with workspace_id, FK, index and a working RLS policy via Schema::workspaceTable()', function () {
    // Commits real DDL on the shared test schema (zz_probe_* tables are ignored by the isolation
    // tests and removed by the next `make test-db`).
    $table = 'zz_probe_'.Str::lower(Str::random(10));
    $owner = DB::connection('pgsql_owner');

    // The FK DDL locks `workspaces`, so it runs before this test's own transaction writes there.
    // DDL is transactional: parallel workers see the table only with its policy in place.
    $owner->transaction(fn () => Schema::connection('pgsql_owner')->workspaceTable($table, function (Blueprint $t): void {
        $t->ulid('id')->primary();
        $t->string('label');
    }));

    try {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);
        $a = Tenancy::workspace('Alpha', [$sub => 'owner']);
        $b = Tenancy::workspace('Bravo', [$sub => 'owner']);

        $meta = DB::selectOne(
            "select c.relrowsecurity,
                    (select count(*) from pg_policies p where p.tablename = c.relname) as policies,
                    (select count(*) from pg_constraint k where k.conrelid = c.oid and k.contype = 'f'
                        and k.confrelid = 'workspaces'::regclass) as fks,
                    (select count(*) from pg_indexes i where i.tablename = c.relname and i.indexdef like '%(workspace_id)%') as indexes
             from pg_class c where c.relname = ?",
            [$table],
        );
        expect([$meta->relrowsecurity, $meta->policies, $meta->fks, $meta->indexes])->toBe([true, 1, 1, 1]);

        $scope = app(WorkspaceScope::class);
        $inA = WorkspaceContext::scoped($sub, $a['id'], 'owner');
        $inB = WorkspaceContext::scoped($sub, $b['id'], 'owner');

        $scope->run($inA, fn () => DB::table($table)->insert(['id' => (string) Str::ulid(), 'workspace_id' => $a['id'], 'label' => 'a']));
        $scope->run($inB, fn () => DB::table($table)->insert(['id' => (string) Str::ulid(), 'workspace_id' => $b['id'], 'label' => 'b']));

        expect($scope->run($inA, fn () => DB::table($table)->pluck('label')->all()))->toBe(['a']);
        expect(fn () => $scope->run($inA, fn () => DB::table($table)->insert(['id' => (string) Str::ulid(), 'workspace_id' => $b['id'], 'label' => 'x'])))
            ->toThrow(QueryException::class, 'row-level security');
    } finally {
        // No DROP here: it needs an exclusive lock on `workspaces` that parallel workers' open
        // test transactions hold, and the lock queue would stall the whole run. zz_probe_* tables
        // are ignored by the isolation tests and vanish with the next `make test-db`.
    }
});

it('lets the RLS predicate use the workspace_id index (no cast on the column)', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    $a = Tenancy::workspace('Alpha', [$sub => 'owner']);

    $plan = app(WorkspaceScope::class)->run(WorkspaceContext::scoped($sub, $a['id'], 'owner'), function (): string {
        DB::statement('set local enable_seqscan = off');

        return implode("\n", array_map(fn ($r) => $r->{'QUERY PLAN'}, DB::select('explain select * from workspace_members')));
    });

    expect($plan)->toContain('Index')->not->toContain('Seq Scan');
    expect(DB::selectOne("select qual from pg_policies where tablename = 'workspace_members'")->qual)->not->toContain('::text =');
});

it('calls the SECURITY DEFINER lookups only from Tenancy application and infrastructure code', function () {
    $allowed = ['Modules/Tenancy/Application/', 'Modules/Tenancy/Infrastructure/', 'Modules/Tenancy/Database/'];
    $offenders = [];

    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
        if (preg_match('/venttask_(member_workspaces|workspaces_for_orgs|free_workspaces_created_by|invitations_for|invitation_finish|invitation_of_old_link|invite_link_for|deleted_workspaces_of|deleted_memberships_of|deleted_org_ids)\s*\(/', $file->getContents()) !== 1) {
            continue;
        }

        $path = str_replace('\\', '/', $file->getRealPath());
        if (! collect($allowed)->contains(fn ($prefix) => str_contains($path, $prefix))) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

/*
 * M6.6 E3: the public form's token lookup crosses workspaces (as the owner role). It is called from
 * exactly one place — the PublicForm query — which hashes the token first and then works only inside
 * that one workspace's scope.
 */
it('calls the public form token lookup only from the PublicForm query', function () {
    $offenders = [];
    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
        if (preg_match('/venttask_form_for_token\s*\(/', $file->getContents()) !== 1) {
            continue;
        }
        $path = str_replace('\\', '/', $file->getRealPath());
        if (! str_ends_with($path, 'Modules/Tasks/Application/Queries/PublicForm.php') && ! str_contains($path, 'Modules/Tasks/Database/Migrations/')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

/*
 * M7.9 (ADR-0023): the public board's token lookup crosses workspaces (as the owner role). It is called
 * from exactly one place — the PublicBoard query — which hashes the token first and then works only
 * inside that one workspace's scope, narrowed to the link's project.
 */
it('calls the public board token lookup only from the PublicBoard query', function () {
    $offenders = [];
    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
        if (preg_match('/venttask_board_for_token\s*\(/', $file->getContents()) !== 1) {
            continue;
        }
        $path = str_replace('\\', '/', $file->getRealPath());
        if (! str_ends_with($path, 'Modules/Tasks/Application/Queries/PublicBoard.php') && ! str_contains($path, 'Modules/Tasks/Database/Migrations/')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});
