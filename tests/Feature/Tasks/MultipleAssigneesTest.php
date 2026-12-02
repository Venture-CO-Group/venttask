<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Export\Application\Actions\ExportFiles;
use App\Modules\Export\Application\Queries\ProjectExport;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Tasks\Application\Actions\ForgetErasedAssignments;
use App\Modules\Tasks\Application\Actions\RepairAssigneeDrift;
use App\Modules\Tasks\Application\Actions\TaskAssignees;
use App\Modules\Tasks\Domain\Contracts\MemberHandover;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M7.2a — several assignees on one task (ADR-0027, Figma 182:28544). The list is ordered, its first
 * entry is the primary and stays `assignee_sub` in /v1; the old writes replace only the primary.
 */

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->json('data');
});

function maTask(object $test, array $body = []): array
{
    return $test->postJson(Api::url($test->ws, 'tasks'), ['title' => 'Translate landing', 'project_id' => $test->project['id'], ...$body], Api::key())->assertCreated()->json('data');
}

function maPut(object $test, array $task, array $subs, ?int $version = null): TestResponse
{
    return $test->putJson(Api::url($test->ws, "tasks/{$task['id']}/assignees"), ['assignees' => $subs], Api::ifMatch($version ?? $task['version']));
}

function maRows(object $test, string $taskId): array
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('task_assignees')->where('task_id', $taskId)->orderBy('position')->pluck('sub')->all());
}

function maInbox(object $test, string $as): array
{
    app(DrainOutbox::class)->handle(500);
    $test->actingAs(Api::user($as));
    $items = $test->getJson('/api/v1/me/inbox')->assertOk()->json('items');
    $test->actingAs(Api::user($test->t['member']));

    return $items;
}

describe('the list — PUT …/assignees (ADR-0027)', function () {
    it('writes an ordered list; the first is the primary (assignee_sub) and the version moves on', function () {
        $task = maTask($this);
        expect($task['assignees'])->toBe([]);

        $res = maPut($this, $task, [$this->t['member2'], $this->t['member'], $this->t['admin']])->assertOk()->assertHeader('ETag', '"2"');
        expect($res->json('data'))->toMatchArray(['assignee_sub' => $this->t['member2'], 'assignees' => [$this->t['member2'], $this->t['member'], $this->t['admin']], 'version' => 2]);
        expect(maRows($this, $task['id']))->toBe([$this->t['member2'], $this->t['member'], $this->t['admin']]);

        // Reorder: the new first is the primary.
        $res = maPut($this, $task, [$this->t['admin'], $this->t['member2']], 2)->assertOk();
        expect($res->json('data'))->toMatchArray(['assignee_sub' => $this->t['admin'], 'assignees' => [$this->t['admin'], $this->t['member2']]]);
        // Empty: unassigned.
        expect(maPut($this, $task, [], 3)->assertOk()->json('data'))->toMatchArray(['assignee_sub' => null, 'assignees' => []]);
    });

    it('requires If-Match and answers a stale version with 409 and the current list (rule 7)', function () {
        $task = maTask($this);
        $this->putJson(Api::url($this->ws, "tasks/{$task['id']}/assignees"), ['assignees' => [$this->t['member']]])->assertStatus(428);
        maPut($this, $task, [$this->t['member2']])->assertOk();

        maPut($this, $task, [$this->t['admin']], 1)->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('current.assignees', [$this->t['member2']]);
    });

    it('refuses more than 20, duplicates, non-members, and in a private project anyone outside it (rule 2)', function () {
        $task = maTask($this);
        $many = array_map(fn () => Tenancy::sub(), range(1, 21));
        maPut($this, $task, $many)->assertStatus(422)->assertJsonValidationErrors(['assignees']);
        maPut($this, $task, [$this->t['member2'], $this->t['member2']])->assertStatus(422);
        maPut($this, $task, [$this->t['member2'], 'sub-nobody'])->assertStatus(422)->assertJsonPath('code', 'assignee_not_member');

        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $secret = maTask($this, ['project_id' => $private['id']]);
        maPut($this, $secret, [$this->t['member'], $this->t['member2']])->assertStatus(422)->assertJsonPath('code', 'assignee_cannot_see');
        // The picker's list (Figma 182:28632): only who may be assigned; editors only; 404 for outsiders.
        $assignable = fn () => $this->getJson(Api::url($this->ws, "projects/{$private['id']}/assignable"));
        // Its member, and the workspace owner and admins (they may see every project) — not member2.
        expect($assignable()->assertOk()->json('data'))->toContain($this->t['member'])->not->toContain($this->t['member2'], $this->t['guest']);
        $this->actingAs(Api::user($this->t['guest']));
        $assignable()->assertNotFound();
        $this->actingAs(Api::user($this->t['member']));
        Api::addToProject($this->ws, $this->t['member'], $private['id'], $this->t['member2'], 'commenter');
        maPut($this, $secret, [$this->t['member'], $this->t['member2']])->assertOk();
        expect(maRows($this, $secret['id']))->toBe([$this->t['member'], $this->t['member2']]);
    });

    it('lets only editors change the list; another workspace\'s task is 404', function () {
        $task = maTask($this);
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['guest'], 'commenter');
        $this->actingAs(Api::user($this->t['guest']));
        maPut($this, $task, [$this->t['guest']])->assertForbidden();

        $other = Api::team('Bravo');
        $this->actingAs(Api::user($other['member']));
        $this->putJson(Api::url($other['ws'], "tasks/{$task['id']}/assignees"), ['assignees' => []], Api::ifMatch(1))->assertNotFound();
    });
});

describe('who may change the list (security review)', function () {
    it('does not let an assignee of a private task hand it on (commenter → 403)', function () {
        $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine'], Api::key())->assertCreated()->json('data');
        maPut($this, $private, [$this->t['member'], $this->t['member2']])->assertOk();

        $this->actingAs(Api::user($this->t['member2']));
        maPut($this, $private, [$this->t['member'], $this->t['member2'], $this->t['admin']], 2)->assertForbidden();
        // Even a malformed body: the right is checked first.
        $this->putJson(Api::url($this->ws, "tasks/{$private['id']}/assignees"), ['assignees' => 'x'], Api::ifMatch(2))->assertForbidden();
    });

    it('answers 404 — never 422 — for a task in a private project one cannot see', function () {
        $secretProject = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $secret = maTask($this, ['project_id' => $secretProject['id']]);

        $this->actingAs(Api::user($this->t['member2']));
        $this->putJson(Api::url($this->ws, "tasks/{$secret['id']}/assignees"), ['assignees' => 'not-a-list'], Api::ifMatch(1))->assertNotFound();
        $this->getJson(Api::url($this->ws, "projects/{$secretProject['id']}/assignable"))->assertNotFound();
    });

    it('checks only who is new: an assignee who lost access stays on when the primary is replaced', function () {
        $task = maTask($this);
        maPut($this, $task, [$this->t['member'], $this->t['member2']])->assertOk();
        // The project turns private; member2 is not one of its members.
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch($this->project['version'] ?? 1))->assertOk();
        $r = $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['assignee_sub' => $this->t['owner']], Api::ifMatch(2))->assertOk()->json('data');
        expect($r['assignees'])->toBe([$this->t['owner'], $this->t['member2']]);
        // …but it does not see the task, and no notification reaches them about it.
        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->assertNotFound();
    });

    it('lists the assignable people with a constant number of queries (no N+1)', function () {
        $url = Api::url($this->ws, "projects/{$this->project['id']}/assignable");
        $count = function () use ($url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $small = $count();
        foreach (range(1, 15) as $i) {
            $sub = Tenancy::sub();
            Tenancy::profile($sub);
            Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'sub' => $sub, 'role' => 'member', 'created_at' => now(), 'updated_at' => now()]));
        }
        expect($count())->toBe($small)
            ->and($this->getJson($url)->json('data'))->toHaveCount(5 - 1 + 15); // everyone but the guest
    });
});

describe('old /v1 clients (contract)', function () {
    it('PATCH assignee_sub replaces only the primary; the others stay; null promotes the next', function () {
        $task = maTask($this, ['assignee_sub' => $this->t['member']]);
        expect($task)->toMatchArray(['assignee_sub' => $this->t['member'], 'assignees' => [$this->t['member']]]);
        maPut($this, $task, [$this->t['member'], $this->t['member2'], $this->t['admin']])->assertOk();

        // A new person: the old primary is replaced.
        $r = $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['assignee_sub' => $this->t['owner']], Api::ifMatch(2))->assertOk()->json('data');
        expect($r['assignees'])->toBe([$this->t['owner'], $this->t['member2'], $this->t['admin']])->and($r['assignee_sub'])->toBe($this->t['owner']);
        // Someone already on it: moves to the front, replacing the primary.
        $r = $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['assignee_sub' => $this->t['admin']], Api::ifMatch(3))->assertOk()->json('data');
        expect($r['assignees'])->toBe([$this->t['admin'], $this->t['member2']]);
        // null: the primary leaves, the next steps up — nobody else is lost.
        $r = $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['assignee_sub' => null], Api::ifMatch(4))->assertOk()->json('data');
        expect($r)->toMatchArray(['assignee_sub' => $this->t['member2'], 'assignees' => [$this->t['member2']]]);
    });

    it('bulk assign sets the primary and its Undo puts the whole list back', function () {
        $task = maTask($this);
        maPut($this, $task, [$this->t['member'], $this->t['member2']])->assertOk();
        $bulk = $this->postJson(Api::url($this->ws, 'tasks/bulk'), ['action' => 'assign', 'task_ids' => [$task['id']], 'value' => ['assignee_sub' => $this->t['admin']]], Api::key())->assertOk();
        expect(maRows($this, $task['id']))->toBe([$this->t['admin'], $this->t['member2']]);

        $this->postJson('/api/v1/undo/'.$bulk->json('undo_token'), [], Api::key())->assertSuccessful();
        expect(maRows($this, $task['id']))->toBe([$this->t['member'], $this->t['member2']]);
        expect($this->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->json('data.assignee_sub'))->toBe($this->t['member']);
    });

    it('keeps the invariant: assignee_sub is position 0, null exactly when the list is empty', function () {
        $task = maTask($this, ['assignee_sub' => $this->t['member2']]);
        maPut($this, $task, [$this->t['admin'], $this->t['member2']])->assertOk();
        $bad = Api::inScope($this->ws, $this->t['owner'], fn () => DB::select(
            'select t.id from tasks t where t.workspace_id = ? and t.assignee_sub is distinct from (select a.sub from task_assignees a where a.task_id = t.id and a.position = 0)',
            [$this->ws['id']],
        ));
        expect($bad)->toBe([]);
    });

    it('repairs a drift left by the previous release (the nightly tasks:check-assignees)', function () {
        $task = maTask($this, ['assignee_sub' => $this->t['member']]);
        maPut($this, $task, [$this->t['member'], $this->t['member2']])->assertOk();
        // The old code wrote only the mirror. (The command runs this on the owner connection.)
        $repaired = Api::inScope($this->ws, $this->t['owner'], function () use ($task): int {
            DB::table('tasks')->where('id', $task['id'])->update(['assignee_sub' => $this->t['admin']]);

            return app(RepairAssigneeDrift::class)->handle(DB::connection());
        });
        // "Replace the primary", as the old code meant: the one taken off loses the task (rule 2).
        expect($repaired)->toBe(1)->and(maRows($this, $task['id']))->toBe([$this->t['admin'], $this->t['member2']]);
        $after = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $task['id'])->first(['assignee_sub', 'version']));
        expect($after->assignee_sub)->toBe($this->t['admin'])->and((int) $after->version)->toBe(3)
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'task.assignees_repaired')->where('subject_id', $task['id'])->value('actor_sub')))->toBe('system:assignees');
        expect(Artisan::call('tasks:check-assignees'))->toBe(0);
    });
});

describe('every assignee (ADR-0027 consequences)', function () {
    it('notifies only the newly added, naming the others; the assignees follow the task', function () {
        $task = maTask($this, ['assignee_sub' => $this->t['member2']]);
        maPut($this, $task, [$this->t['member2'], $this->t['admin'], $this->t['owner']])->assertOk();

        $admin = collect(maInbox($this, $this->t['admin']))->where('kind', 'assigned')->where('task.id', $task['id']);
        expect($admin)->toHaveCount(1)
            ->and($admin->first()['with'])->toBe(['name' => Api::user($this->t['member2'])->name ?? $admin->first()['with']['name'], 'others' => 1])
            ->and($admin->first()['task']['assignees'])->toBe([$this->t['member2'], $this->t['admin'], $this->t['owner']]);
        // member2 was already on it: one line (from the create), not a second.
        expect(collect(maInbox($this, $this->t['member2']))->where('kind', 'assigned')->where('task.id', $task['id']))->toHaveCount(1);

        $followers = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('task_followers')->where('task_id', $task['id'])->pluck('sub')->all());
        expect($followers)->toContain($this->t['admin'], $this->t['owner'], $this->t['member2']);
    });

    it('puts the task in every assignee\'s My Day and lets a commenter assignee complete it (spec 5.2)', function () {
        $task = maTask($this, ['due_on' => now()->format('Y-m-d')]);
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['guest'], 'commenter');
        maPut($this, $task, [$this->t['member2'], $this->t['guest']])->assertOk();

        $this->actingAs(Api::user($this->t['guest']));
        $day = $this->getJson('/api/v1/me/day?workspace=all')->assertOk()->json('blocks');
        expect(collect($day)->flatten(1)->pluck('id'))->toContain($task['id']);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['completed' => true], Api::ifMatch(2))->assertOk();
    });

    it('shows a private task (no project) to every assignee, and nobody else', function () {
        $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine'], Api::key())->assertCreated()->json('data');
        maPut($this, $private, [$this->t['member'], $this->t['member2']])->assertOk();

        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson(Api::url($this->ws, "tasks/{$private['id']}"))->assertOk()->assertJsonPath('data.role', 'commenter');
        $this->actingAs(Api::user($this->t['admin']));
        $this->getJson(Api::url($this->ws, "tasks/{$private['id']}"))->assertNotFound();
    });

    it('lets any assignee decide an approval; the first decision counts (owner, 2026-12-02)', function () {
        $approval = maTask($this, ['type' => 'approval']);
        maPut($this, $approval, [$this->t['member2'], $this->t['admin']])->assertOk();

        $this->actingAs(Api::user($this->t['admin']));
        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(2))->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'rejected'], Api::ifMatch(2))->assertStatus(409);
        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'rejected'], Api::ifMatch(3))
            ->assertStatus(422)->assertJsonPath('code', 'approval_already_decided');
    });

    it('counts a task in full for every assignee in the Workload', function () {
        $task = maTask($this, ['start_on' => '2026-11-30', 'due_on' => '2026-12-04']);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $task['id'])->update(['estimate_minutes' => 120]));
        maPut($this, $task, [$this->t['member'], $this->t['member2']])->assertOk();

        $data = $this->getJson(Api::url($this->ws, 'workload?'.http_build_query(['from' => '2026-11-30', 'project' => $this->project['id']])))->assertOk()->json('data');
        foreach ([$this->t['member'], $this->t['member2']] as $sub) {
            $row = collect($data['people'])->firstWhere('sub', $sub);
            expect($row['cells'][0])->toMatchArray(['minutes' => 120, 'count' => 1])->and($row['cells'][0]['tasks'])->toBe([$task['id']]);
        }
    });

    it('Dashboard: the estimate counts for every assignee, logged time for whoever logged it (owner, 2026-12-02)', function () {
        $task = maTask($this);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $task['id'])->update(['estimate_minutes' => 120]));
        maPut($this, $task, [$this->t['member'], $this->t['member2']])->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/time-entries"), ['minutes' => 30], Api::key())->assertCreated();
        $this->actingAs(Api::user($this->t['admin'])); // logs time without being an assignee
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/time-entries"), ['minutes' => 15], Api::key())->assertCreated();
        $this->actingAs(Api::user($this->t['member']));

        $rows = collect($this->getJson(Api::url($this->ws, "dashboard?project={$this->project['id']}"))->assertOk()->json('data.time_by_assignee'))->keyBy('sub');
        expect($rows[$this->t['member']])->toMatchArray(['estimate_minutes' => 120, 'logged_minutes' => 0])
            ->and($rows[$this->t['member2']])->toMatchArray(['estimate_minutes' => 120, 'logged_minutes' => 30])
            ->and($rows[$this->t['admin']])->toMatchArray(['estimate_minutes' => 0, 'logged_minutes' => 15]);
    });

    it('lists every assignee on the board with a constant number of queries (no N+1)', function () {
        $url = Api::url($this->ws, "projects/{$this->project['id']}/tasks");
        $count = function () use ($url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $first = maTask($this);
        maPut($this, $first, [$this->t['member'], $this->t['member2']])->assertOk();
        $small = $count();
        foreach (range(1, 12) as $i) {
            $task = maTask($this, ['title' => "T{$i}"]);
            maPut($this, $task, [$this->t['member2'], $this->t['admin'], $this->t['owner']])->assertOk();
        }
        expect($count())->toBe($small);

        $rows = collect($this->getJson($url)->json('data'))->keyBy('id');
        expect($rows[$first['id']]['assignees'])->toBe([$this->t['member'], $this->t['member2']]);
    });

    // Erasure (AccountErased → ForgetErasedAssignments) runs on the owner connection: tests/Feature/Accounts/AccountErasureTest.

    it('hands a leaver\'s place in the list to the chosen member, or takes them off', function () {
        $a = maTask($this);
        maPut($this, $a, [$this->t['member2'], $this->t['admin']])->assertOk();
        $b = maTask($this, ['title' => 'B']);
        maPut($this, $b, [$this->t['admin'], $this->t['member2'], $this->t['owner']])->assertOk();
        $c = maTask($this, ['title' => 'C']);
        maPut($this, $c, [$this->t['member2'], $this->t['member']])->assertOk();

        expect(Api::inScope($this->ws, $this->t['owner'], fn () => app(MemberHandover::class)->openAssigned($this->t['member2'])))->toBe(3);
        Api::inScope($this->ws, $this->t['owner'], fn () => app(MemberHandover::class)->handOver(app(WorkspaceContext::class), $this->t['member2'], $this->t['member']));

        expect(maRows($this, $a['id']))->toBe([$this->t['member'], $this->t['admin']])
            ->and(maRows($this, $b['id']))->toBe([$this->t['admin'], $this->t['member'], $this->t['owner']])
            ->and(maRows($this, $c['id']))->toBe([$this->t['member']]);
    });

    it('exports every assignee in an "Assignees" column; "Assignee" stays the primary', function () {
        $task = maTask($this);
        maPut($this, $task, [$this->t['member2'], $this->t['admin']])->assertOk();
        $export = app(ProjectExport::class);
        $data = Api::inScope($this->ws, $this->t['member'], fn () => $export->read(app(WorkspaceContext::class), $this->project['id'], false), 'member');
        $row = collect($data['tasks'])->firstWhere('id', $task['id']);
        expect($row['assignee']['sub'])->toBe($this->t['member2'])
            ->and(array_column($row['assignees'], 'sub'))->toBe([$this->t['member2'], $this->t['admin']]);

        $csv = ExportFiles::csv($data);
        expect(str_getcsv(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))[0]))->toContain('Assignees');
    });

    it('copies the whole list when a task is duplicated with its assignee', function () {
        $task = maTask($this);
        maPut($this, $task, [$this->t['member2'], $this->t['admin']])->assertOk();
        $copy = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/duplicate"), ['title' => 'Copy', 'include' => ['assignee' => true]], Api::key())->assertCreated()->json('data');
        expect($copy['assignees'])->toBe([$this->t['member2'], $this->t['admin']]);
    });

    it('caps a list at TaskAssignees::MAX', function () {
        expect(TaskAssignees::MAX)->toBe(20)
            ->and(TaskAssignees::withPrimary(['a', 'b', 'c'], 'c'))->toBe(['c', 'b'])
            ->and(TaskAssignees::withPrimary(['a', 'b'], null))->toBe(['b'])
            ->and(TaskAssignees::withPrimary([], 'x'))->toBe(['x']);
    });
});
