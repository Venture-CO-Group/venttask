<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Notifications\Application\Actions\NotifyDueTasks;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\DeletionRollbackGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.12 (spec 5.1, 18): the owner deletes the workspace after typing its name. At once every member
 * (the owner too) gets 404 on it, it leaves every list and stops every outward channel; for 30 days
 * the owner may export it and restore it from their account; then the daily purge erases it
 * (WorkspacePurgeTest). The ventSSO organisation stays, and no sign-in or resync brings it back.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-01 10:00:00 UTC'));
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team('Alpha');
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
});

function wsDelete(object $test, string $as, ?string $name = 'Alpha', ?array $ws = null): TestResponse
{
    $test->actingAs(Api::user($as));

    return $test->postJson(Api::url($ws ?? $test->ws, 'deletion'), $name === null ? [] : ['name' => $name], Api::key());
}

function wsAudit(array $ws, string $sub, string $action): int
{
    return (int) Api::inScope($ws, $sub, fn () => DB::table('audit_logs')->where('workspace_id', $ws['id'])->where('action', $action)->count());
}

describe('deleting a workspace — M6.12', function () {
    it('lets the owner delete it with the typed name, and from then on it is 404 for everyone, the owner too', function () {
        $res = wsDelete($this, $this->t['owner'])->assertOk();
        expect($res->json('data.purge_after'))->toBe('2026-12-31T10:00:00Z')
            ->and($res->json('data.redirect'))->toBe('/me/deleted-workspaces');

        foreach (['owner', 'admin', 'member', 'guest'] as $role) {
            $this->actingAs(Api::user($this->t[$role]));
            $this->get("/w/{$this->ws['slug']}")->assertNotFound();
            $this->getJson(Api::url($this->ws, 'projects'))->assertNotFound();
            $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertNotFound();
            expect($this->getJson('/me/workspaces')->assertOk()->json('workspaces'))->toBe([]);
        }
        expect(wsAudit($this->ws, $this->t['owner'], 'workspace.deleted'))->toBe(1);
    });

    it('refuses a name that is not the workspace\'s, and deletes nothing', function () {
        wsDelete($this, $this->t['owner'], 'alpha')->assertUnprocessable()->assertJsonPath('code', 'workspace_name_mismatch');
        wsDelete($this, $this->t['owner'], null)->assertUnprocessable()->assertJsonPath('code', 'workspace_name_mismatch');
        $this->getJson(Api::url($this->ws, 'projects'))->assertOk();
    });

    it('refuses admins, members and guests (403) and is 404 for another workspace\'s owner', function () {
        foreach (['admin', 'member', 'guest'] as $role) {
            wsDelete($this, $this->t[$role])->assertForbidden();
        }
        $beta = Api::team('Beta');
        wsDelete($this, $beta['owner'])->assertNotFound();
        $this->actingAs(Api::user($this->t['owner']))->getJson(Api::url($this->ws, 'projects'))->assertOk();
    });

    it('takes it out of the switcher and leaves the owner\'s other workspaces alone', function () {
        Tenancy::join(['org_id' => Api::team('Beta')['ws']['org_id']], $this->t['owner'], 'member');
        wsDelete($this, $this->t['owner'])->assertOk();

        expect(collect($this->getJson('/me/workspaces')->json('workspaces'))->pluck('name')->all())->toBe(['Beta']);
        $this->get('/app')->assertRedirect();
    });

    it('stops its invitations, its invite link and its public forms', function () {
        $link = $this->postJson(Api::url($this->ws, 'invite-link'), ['allowed_domain' => null], Api::key())->assertCreated()->json('data.url');
        $this->postJson(Api::url($this->ws, 'invitations'), ['emails' => ['new@example.test'], 'role' => 'member'], Api::key())->assertSuccessful();
        $form = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/forms"), ['name' => 'Intake'], Api::key())->assertCreated()->json('data');
        $formToken = substr((string) $form['url'], strrpos((string) $form['url'], '/') + 1);
        $invitations = fn (): int => count(DB::select('select id from venttask_invitations_for(?, null, null)', ['new@example.test']));
        $this->get('/f/'.$formToken)->assertOk();
        expect($invitations())->toBe(1);

        wsDelete($this, $this->t['owner'])->assertOk();

        $this->get('/f/'.$formToken)->assertNotFound();
        expect($invitations())->toBe(0);
        $joiner = Tenancy::sub();
        Tenancy::profile($joiner);
        $this->actingAs(Api::user($joiner))->postJson('/api/v1/join/'.substr((string) $link, strrpos((string) $link, '/') + 1))->assertStatus(410);
    });

    it('stops the calendar feed\'s tasks and the due-date notifications', function () {
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Report', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member'], 'due_on' => '2026-12-01'], Api::key())->assertCreated()->json('data');
        $this->actingAs(Api::user($this->t['member']));
        $feed = $this->postJson(Api::url($this->ws, 'me/integrations/calendar'), [], Api::key())->assertSuccessful()->json('data.calendar.url');
        $feedPath = (string) parse_url((string) $feed, PHP_URL_PATH);
        expect($this->get($feedPath)->assertOk()->getContent())->toContain($task['id']);

        wsDelete($this, $this->t['owner'])->assertOk();

        expect($this->get($feedPath)->assertOk()->getContent())->not->toContain($task['id']);
        $told = Api::inScope($this->ws, $this->t['owner'], fn () => app(NotifyDueTasks::class)->run(DB::connection(), new DateTimeImmutable('2026-12-01 10:00:00 UTC')));
        expect($told)->toBe(0);
    });

    it('is not brought back by a sign-in or a membership resync — the ventSSO organisation stays', function () {
        wsDelete($this, $this->t['owner'])->assertOk();

        // ventSSO still lists the organisation and its members (nothing was removed there) …
        expect(collect(Tenancy::directory()->membershipsFor($this->t['admin']))->pluck('org_id')->all())->toContain($this->ws['org_id']);
        foreach (['owner', 'admin', 'member'] as $role) {
            $memberships = app(MembershipMirror::class)->syncFor($this->t[$role]);
            expect(collect($memberships)->pluck('orgId')->all())->not->toContain($this->ws['org_id']);
        }
        // … and no second workspace is materialised for it.
        $rows = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspaces')->where('org_id', $this->ws['org_id'])->count());
        expect($rows)->toBe(1);
        $this->actingAs(Api::user($this->t['admin']))->get("/w/{$this->ws['slug']}")->assertNotFound();
    });
});

describe('the owner\'s deleted workspaces — M6.12', function () {
    it('lists it for its owner only, with the day it will be erased', function () {
        wsDelete($this, $this->t['owner'])->assertOk();

        $this->actingAs(Api::user($this->t['owner']))->getJson('/api/v1/me/deleted-workspaces')->assertOk()
            ->assertJsonPath('data.0.id', $this->ws['id'])->assertJsonPath('data.0.name', 'Alpha')->assertJsonPath('data.0.purge_after', '2026-12-31T10:00:00Z');
        $this->get('/me/deleted-workspaces')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Workspace/Deleted')->has('deleted', 1)->where('maxFree', 3));
        foreach (['admin', 'member', 'guest'] as $role) {
            $this->actingAs(Api::user($this->t[$role]))->getJson('/api/v1/me/deleted-workspaces')->assertOk()->assertJsonPath('data', []);
        }
    });

    it('lets the owner restore it as it was, within the window, and it is back for everyone', function () {
        wsDelete($this, $this->t['owner'])->assertOk();
        foreach (['admin', 'member'] as $role) {
            $this->actingAs(Api::user($this->t[$role]))->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())->assertNotFound();
        }
        $beta = Api::team('Beta');
        $this->actingAs(Api::user($beta['owner']))->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())->assertNotFound();

        $this->actingAs(Api::user($this->t['owner']))->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())
            ->assertOk()->assertJsonPath('data.slug', $this->ws['slug']);

        $this->actingAs(Api::user($this->t['member']))->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();
        expect(wsAudit($this->ws, $this->t['owner'], 'workspace.restored'))->toBe(1);
        $told = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspaces')->where('id', $this->ws['id'])->value('deleted_at'));
        expect($told)->toBeNull();
    });

    it('closes export and restore once the 30 days have passed', function () {
        wsDelete($this, $this->t['owner'])->assertOk();
        $this->travelTo(new DateTimeImmutable('2026-12-31 10:00:01 UTC'));

        $this->actingAs(Api::user($this->t['owner']))->getJson('/api/v1/me/deleted-workspaces')->assertJsonPath('data', []);
        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())->assertNotFound();
        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/exports", [], Api::key())->assertNotFound();
    });

    it('refuses a restore that would go over the free-workspace cap', function () {
        DB::table('workspaces')->where('id', $this->ws['id']); // the cap counts workspaces created by the owner
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspaces')->where('id', $this->ws['id'])->update(['created_by_sub' => $this->t['owner']]));
        wsDelete($this, $this->t['owner'])->assertOk();
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->postJson('/workspaces', ['name' => $name], Api::key())->assertRedirect();
        }

        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())
            ->assertUnprocessable()->assertJsonPath('code', 'workspace_limit_reached');
    });

    it('lets the owner build and download the full export of the deleted workspace, and nobody else', function () {
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Keep me', 'project_id' => $this->project['id']], Api::key())->assertCreated();
        wsDelete($this, $this->t['owner'])->assertOk();
        $base = "/api/v1/me/deleted-workspaces/{$this->ws['id']}/exports";

        $this->actingAs(Api::user($this->t['admin']))->postJson($base, [], Api::key())->assertNotFound();
        $id = $this->actingAs(Api::user($this->t['owner']))->postJson($base, [], Api::key())->assertStatus(202)->json('data.id');
        $run = collect($this->getJson($base)->assertOk()->json('data'))->firstWhere('id', $id);
        expect($run['status'])->toBe('done');
        $url = $this->getJson("{$base}/{$id}/download")->assertOk()->json('data.url');
        expect($url)->toContain('disposition=attachment');
        $archive = json_decode($this->storage->get("{$this->ws['id']}/exports/{$id}.json"), true);
        expect(collect($archive['projects'][0]['data'] ?? $archive['projects'][0]['tasks'] ?? [])->toJson())->toContain('Keep me');

        $this->actingAs(Api::user($this->t['admin']))->getJson("{$base}/{$id}/download")->assertNotFound();
    });
});

describe('an owner removed or demoted in ventSSO meanwhile — review B1', function () {
    it('loses the deleted workspace at once: list, export and restore are 404', function (string $change) {
        wsDelete($this, $this->t['owner'])->assertOk();
        if ($change === 'removed') {
            Tenancy::directory()->removeMember($this->ws['org_id'], $this->t['owner']);
        } else {
            Tenancy::directory()->changeRole($this->ws['org_id'], $this->t['owner'], 'admin');
        }

        $this->actingAs(Api::user($this->t['owner']));
        $this->getJson('/api/v1/me/deleted-workspaces')->assertOk()->assertJsonPath('data', []);
        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/exports", [], Api::key())->assertNotFound();
        $this->getJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/exports")->assertNotFound();
        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())->assertNotFound();

        // The mirror applied ventSSO's change to the deleted workspace's row (a removal or a demotion only).
        $role = Api::inScope($this->ws, $this->t['admin'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->where('sub', $this->t['owner'])->value('role'));
        expect($role)->toBe($change === 'removed' ? null : 'admin');
    })->with(['removed', 'demoted']);

    it('never adds or promotes anyone in a deleted workspace', function () {
        wsDelete($this, $this->t['owner'])->assertOk();
        $newcomer = Tenancy::sub();
        Tenancy::profile($newcomer);
        Tenancy::directory()->changeRole($this->ws['org_id'], $newcomer, 'owner');
        Tenancy::directory()->changeRole($this->ws['org_id'], $this->t['member'], 'owner');
        app(MembershipMirror::class)->syncFor($newcomer);
        app(MembershipMirror::class)->syncFor($this->t['member']);

        $roles = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->pluck('role', 'sub')->all());
        expect($roles)->not->toHaveKey($newcomer)->and($roles[$this->t['member']])->toBe('member');
        $this->actingAs(Api::user($this->t['member']))->getJson('/api/v1/me/deleted-workspaces')->assertJsonPath('data', []);
    });
});

describe('the Danger zone page — M6.12', function () {
    it('opens Settings · General for everyone but a guest', function () {
        foreach (['owner', 'admin', 'member'] as $role) {
            $this->actingAs(Api::user($this->t[$role]))->get("/w/{$this->ws['slug']}/settings/general")->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/General')->where('workspace.role', $role)->where('retentionDays', 30));
        }
        $this->actingAs(Api::user($this->t['guest']))->get("/w/{$this->ws['slug']}/settings/general")->assertNotFound();
    });
});

it('refuses a rollback of the deletion migrations while a deleted workspace exists (security re-review S-1)', function () {
    $guard = fn () => Api::inScope($this->ws, $this->t['owner'], fn () => DeletionRollbackGuard::refuseWhileDeletedWorkspacesExist());
    $guard(); // nothing deleted: allowed

    wsDelete($this, $this->t['owner'])->assertOk();

    expect($guard)->toThrow(RuntimeException::class, 'Deleted workspaces exist');
});

it('ends a timer left running in the deleted workspace instead of showing it', function () {
    $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Timed', 'project_id' => $this->project['id']], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/timer"), [], Api::key())->assertSuccessful();
    expect(DB::select('select id from venttask_running_timer(?)', [$this->t['owner']]))->toHaveCount(1);

    wsDelete($this, $this->t['owner'])->assertOk();

    expect(DB::select('select id from venttask_running_timer(?)', [$this->t['owner']]))->toHaveCount(0)
        ->and(DB::selectOne('select venttask_end_orphan_timer(?, now()) as id', [$this->t['owner']])->id)->not->toBeNull();
    unset($task, $this->storage);
    expect(Str::length('ok'))->toBe(2);
});
