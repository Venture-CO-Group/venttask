<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Platform\Domain\AuditRequiresTransaction;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\RequestId;
use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->sub = Tenancy::sub();
    Tenancy::profile($this->sub);
    $this->ws = Tenancy::workspace('Alpha', [$this->sub => 'owner']);
    $this->ctx = WorkspaceContext::scoped($this->sub, $this->ws['id'], 'owner');
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));
});

function auditRows(WorkspaceContext $ctx, string $action): array
{
    return app(WorkspaceScope::class)->run($ctx, fn () => DB::table('audit_logs')->where('action', $action)->get()->all());
}

it('records actor, workspace, action, before/after and request id', function () {
    app(RequestId::class)->set('req-abcdef12');

    app(WorkspaceScope::class)->run($this->ctx, fn () => app(AuditLog::class)->record(
        'probe.renamed', $this->ws['id'], 'workspace', $this->ws['id'], ['name' => 'Old'], ['name' => 'New'],
    ));

    $row = auditRows($this->ctx, 'probe.renamed')[0];
    expect($row->actor_sub)->toBe($this->sub)
        ->and($row->workspace_id)->toBe($this->ws['id'])
        ->and(json_decode($row->before, true))->toBe(['name' => 'Old'])
        ->and(json_decode($row->after, true))->toBe(['name' => 'New'])
        ->and($row->request_id)->toBe('req-abcdef12');
});

it('is append-only for the app role: no UPDATE or DELETE privilege', function () {
    $privileges = DB::selectOne("select has_table_privilege('audit_logs', 'UPDATE') as u, has_table_privilege('audit_logs', 'DELETE') as d, has_table_privilege('audit_logs', 'TRUNCATE') as t");

    expect([$privileges->u, $privileges->d, $privileges->t])->toBe([false, false, false]);
});

it('records the role change with before and after', function () {
    Tenancy::directory()->changeRole($this->ws['org_id'], $this->sub, 'admin');
    app(MembershipMirror::class)->syncFor($this->sub);

    $row = auditRows($this->ctx, 'membership.role_changed')[0];
    expect(json_decode($row->before, true))->toBe(['role' => 'owner'])
        ->and(json_decode($row->after, true))->toBe(['role' => 'admin']);
});

it('is append-only even for the owner role: a trigger refuses UPDATE, DELETE and TRUNCATE', function () {
    $triggers = DB::select(
        "select tgname, pg_get_triggerdef(oid) as def from pg_trigger where tgrelid = 'audit_logs'::regclass and not tgisinternal order by tgname"
    );
    $definitions = implode("\n", array_map(fn ($t) => $t->def, $triggers));
    expect($definitions)->toContain('BEFORE DELETE OR UPDATE')->toContain('BEFORE TRUNCATE')->toContain('venttask_audit_logs_append_only');

    // Exercise the trigger function itself on a private temp table (no shared locks in parallel runs).
    $owner = DB::connection('pgsql_owner');
    $owner->transaction(function () use ($owner): void {
        $owner->statement('create temp table audit_probe (x int) on commit drop');
        $owner->statement('create trigger audit_probe_guard before update or delete on audit_probe for each row execute function venttask_audit_logs_append_only()');
        $owner->statement('insert into audit_probe values (1)');

        expect(fn () => $owner->transaction(fn () => $owner->statement('update audit_probe set x = 2')))->toThrow(QueryException::class, 'append-only');
        expect(fn () => $owner->transaction(fn () => $owner->statement('delete from audit_probe')))->toThrow(QueryException::class, 'append-only');
    });
});

it('audits workspace creation, membership changes and profile updates', function () {
    $this->post('/workspaces', ['name' => 'Audited'])->assertRedirect();
    $this->patchJson('/me/profile', ['locale' => 'de'])->assertOk();

    $ctx = app(WorkspaceContextResolver::class)->personal($this->sub);
    $rows = app(WorkspaceScope::class)->run($ctx, fn () => DB::table('audit_logs')->whereIn('actor_sub', [$this->sub, 'system:ventsso'])->get());

    expect($rows->pluck('action')->all())->toContain('workspace.created', 'membership.added', 'profile.updated');

    $profile = $rows->firstWhere('action', 'profile.updated');
    expect($profile->workspace_id)->toBeNull()
        ->and(json_decode($profile->before, true))->toBe(['locale' => 'en'])
        ->and(json_decode($profile->after, true))->toBe(['locale' => 'de']);
});

it('shows account-level audit rows to their own account only', function () {
    $this->patchJson('/me/profile', ['locale' => 'hu'])->assertOk();
    $other = Tenancy::sub();

    $mine = app(WorkspaceScope::class)->run(WorkspaceContext::personal($this->sub, []), fn () => DB::table('audit_logs')->whereNull('workspace_id')->count());
    $theirs = app(WorkspaceScope::class)->run(WorkspaceContext::personal($other, []), fn () => DB::table('audit_logs')->whereNull('workspace_id')->count());

    expect($mine)->toBeGreaterThan(0)->and($theirs)->toBe(0);
});

it('records membership changes made in ventSSO with ventSSO as the actor, the member as subject', function () {
    Tenancy::directory()->changeRole($this->ws['org_id'], $this->sub, 'admin');
    app(MembershipMirror::class)->syncFor($this->sub);

    $row = auditRows($this->ctx, 'membership.role_changed')[0];
    expect($row->actor_sub)->toBe('system:ventsso')->and($row->subject_id)->toBe($this->sub);
});

it('records a membership removed in ventSSO, with the old role', function () {
    $other = Tenancy::sub();
    Tenancy::profile($other);
    Tenancy::directory()->changeRole($this->ws['org_id'], $other, 'member');
    app(MembershipMirror::class)->syncFor($other);
    Tenancy::directory()->removeMember($this->ws['org_id'], $other);
    app(MembershipMirror::class)->syncFor($other);

    $row = collect(auditRows($this->ctx, 'membership.removed'))->firstWhere('subject_id', $other);
    expect($row->actor_sub)->toBe('system:ventsso')
        ->and(json_decode($row->before, true))->toBe(['role' => 'member'])
        ->and($row->after)->toBeNull();
});

it('writes audit rows only inside a transaction, atomically with the change', function () {
    DB::rollBack();
    try {
        expect(fn () => app(AuditLog::class)->record('probe.loose', null, actorSub: $this->sub))
            ->toThrow(AuditRequiresTransaction::class);
    } finally {
        DB::beginTransaction();
    }
});

it('refuses an account-level row without an account (empty app.sub)', function () {
    expect(fn () => DB::transaction(fn () => DB::table('audit_logs')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => null, 'actor_sub' => '', 'action' => 'probe.empty', 'created_at' => now(),
    ])))->toThrow(QueryException::class, 'row-level security');
});

it('keeps audit rows when a workspace is deleted (no foreign key to workspaces)', function () {
    $fks = DB::selectOne("select count(*) as c from pg_constraint where conrelid = 'audit_logs'::regclass and contype = 'f'")->c;
    expect($fks)->toBe(0);
});

it('hides another workspace audit rows', function () {
    $other = Tenancy::sub();
    Tenancy::profile($other);
    $b = Tenancy::workspace('Bravo', [$other => 'owner']);

    $visible = app(WorkspaceScope::class)->run($this->ctx, fn () => DB::table('audit_logs')->where('workspace_id', $b['id'])->count());
    expect($visible)->toBe(0);
});

it('makes its own request id, never the caller id, and echoes it', function () {
    $id = $this->get('/up', ['X-Request-Id' => 'abc-12345678'])->headers->get('X-Request-Id');

    expect($id)->toMatch('/^[0-9A-Z]{26}$/')->not->toBe('abc-12345678');
});
