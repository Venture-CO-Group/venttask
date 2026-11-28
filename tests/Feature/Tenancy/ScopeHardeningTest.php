<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Accounts\Infrastructure\FakeIdentityDirectory;
use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->sub = Tenancy::sub();
    Tenancy::profile($this->sub);
    $this->a = Tenancy::workspace('Alpha', [$this->sub => 'owner']);
});

it('rolls back the request transaction when the scoped request ends in an exception response', function () {
    Route::middleware(['web', 'auth', ScopeToWorkspace::class])->post('/w/{slug}/probe-partial-write', function () {
        DB::table('workspaces')->update(['name' => 'half-written']);

        throw new RuntimeException('boom after a partial write');
    });

    $this->actingAs(UserProfile::query()->findOrFail($this->sub))
        ->post('/w/'.$this->a['slug'].'/probe-partial-write')
        ->assertStatus(500);

    $context = app(WorkspaceContextResolver::class)->forWorkspace($this->sub, $this->a['slug']);
    $name = app(WorkspaceScope::class)->run($context, fn () => DB::table('workspaces')->value('name'));
    expect($name)->toBe('Alpha');
});

it('reports the original SQL error, not a follow-up "transaction aborted" error', function () {
    $context = app(WorkspaceContextResolver::class)->personal($this->sub);

    try {
        DB::transaction(fn () => app(WorkspaceScope::class)->run($context, fn () => DB::select('select * from no_such_table_here')));
        $this->fail('expected a QueryException');
    } catch (QueryException $e) {
        expect($e->getMessage())->toContain('no_such_table_here')->not->toContain('25P02');
    }
});

it('restores the outer scope after a nested scope', function () {
    $b = Tenancy::workspace('Bravo', [$this->sub => 'member']);
    $outer = WorkspaceContext::personal($this->sub, [$this->a['id'], $b['id']]);
    $inner = WorkspaceContext::scoped($this->sub, $b['id'], 'member');
    $scope = app(WorkspaceScope::class);

    $seen = $scope->run($outer, function () use ($scope, $inner): array {
        $scope->run($inner, fn () => null);

        return DB::table('workspaces')->orderBy('name')->pluck('name')->all();
    });

    expect($seen)->toBe(['Alpha', 'Bravo']);
});

it('drops a membership revoked in ventSSO within the resync window, without a new sign-in', function () {
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));
    $this->get('/w/'.$this->a['slug'])->assertOk();

    Tenancy::directory()->removeMember($this->a['org_id'], $this->sub);
    $this->get('/w/'.$this->a['slug'])->assertOk(); // still inside the window

    $this->travel((int) config('venttask.tenancy.membership_resync_seconds') + 1)->seconds();
    $this->get('/w/'.$this->a['slug'])->assertNotFound();
});

it('keeps serving the last mirror when ventSSO is down, and backs off before retrying', function () {
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));
    $this->travel((int) config('venttask.tenancy.membership_resync_seconds') + 1)->seconds();

    $calls = 0;
    app()->instance(IdentityDirectory::class, new class($calls) extends FakeIdentityDirectory
    {
        public function __construct(private int &$calls)
        {
            parent::__construct();
        }

        public function membershipsFor(string $sub): array
        {
            $this->calls++;
            throw new RuntimeException('ventSSO unreachable');
        }
    });
    Log::spy();

    $this->get('/w/'.$this->a['slug'])->assertOk();
    $this->get('/w/'.$this->a['slug'])->assertOk();

    expect($calls)->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'membership_resync_failed')->once();
});

it('stops serving a mirror older than the staleness cap while ventSSO stays down (503, fail closed)', function () {
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));
    app()->instance(IdentityDirectory::class, new class extends FakeIdentityDirectory
    {
        public function membershipsFor(string $sub): array
        {
            throw new RuntimeException('ventSSO unreachable');
        }
    });

    $this->travel((int) config('venttask.tenancy.membership_max_staleness_seconds') + 1)->seconds();

    $this->get('/w/'.$this->a['slug'])->assertStatus(503);
    $this->getJson('/me/workspaces')->assertStatus(503);
});

it('refuses the Fake identity directory in production', function () {
    app()->detectEnvironment(fn () => 'production');
    app()->forgetInstance(IdentityDirectory::class);

    expect(fn () => app(IdentityDirectory::class))->toThrow(RuntimeException::class);
});

it('adds the workspace filter to every Eloquent query as a second line behind RLS', function () {
    app()->instance(WorkspaceContext::class, WorkspaceContext::scoped($this->sub, $this->a['id'], 'owner'));

    $query = ProbeMembership::query();
    expect($query->toSql())->toContain('"workspace_id" in')
        ->and($query->getBindings())->toBe([$this->a['id']]);

    app()->forgetInstance(WorkspaceContext::class);
    expect(fn () => ProbeMembership::query()->get())->not->toThrow(Throwable::class);
    expect(ProbeMembership::query()->toSql())->toContain('0 = 1');
});

it('resolves route bindings only after the workspace scope is set', function () {
    $priority = app(Kernel::class)->getMiddlewarePriority();

    expect(array_search(ScopeToWorkspace::class, $priority, true))
        ->toBeLessThan(array_search(SubstituteBindings::class, $priority, true));
});

it('gives the app role read-only access to the migrations table', function () {
    $privileges = DB::selectOne(
        "select has_table_privilege('migrations', 'SELECT') as s, has_table_privilege('migrations', 'INSERT') as i,
                has_table_privilege('migrations', 'UPDATE') as u, has_table_privilege('migrations', 'DELETE') as d"
    );

    expect([$privileges->s, $privileges->i, $privileges->u, $privileges->d])->toBe([true, false, false, false]);
});

it('pins the search_path of every SECURITY DEFINER function, pg_temp last', function () {
    $functions = DB::select("select proname, proconfig from pg_proc where prosecdef and pronamespace = 'public'::regnamespace");

    expect($functions)->not->toBeEmpty();
    foreach ($functions as $function) {
        expect((string) $function->proconfig)->toContain('search_path=public, pg_temp');
    }
});

final class ProbeMembership extends Model
{
    use BelongsToWorkspace;

    protected $table = 'workspace_members';
}

it('forgets the private-project memberships of someone removed in ventSSO, so a later return starts clean (M5.6 security S4)', function () {
    $t = Api::team();
    $this->actingAs(UserProfile::query()->findOrFail($t['owner']));
    $project = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => 'Board only', 'visibility' => 'private'], Api::key())->assertCreated()->json('data.id');
    Api::addToProject($t['ws'], $t['owner'], $project, $t['member2'], 'admin');

    Tenancy::directory()->removeMember($t['ws']['org_id'], $t['member2']);
    app(MembershipMirror::class)->syncFor($t['member2']);

    $left = Api::inScope($t['ws'], $t['owner'], fn () => DB::table('project_members')->where('sub', $t['member2'])->count());
    expect($left)->toBe(0)
        ->and(Api::inScope($t['ws'], $t['owner'], fn () => DB::table('audit_logs')->where('action', 'project.member_removed')->where('subject_id', $project)->exists()))->toBeTrue();
});
