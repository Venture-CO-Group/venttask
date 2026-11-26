<?php

declare(strict_types=1);

use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    // member2 owns a private project (Secret); member edits a workspace project (Open). One task is in both.
    $this->actingAs(Api::user($this->t['member2']));
    $this->secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
    $this->secretSection = $this->getJson(Api::url($this->ws, "projects/{$this->secret['id']}/tasks"))->json('sections.0.id');
    $this->open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open', 'template' => 'kanban'], Api::key())->json('data');
    $this->openSections = $this->getJson(Api::url($this->ws, "projects/{$this->open['id']}/tasks"))->json('sections');
    $this->shared = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Shared', 'project_id' => $this->open['id'], 'section_id' => $this->openSections[0]['id']], Api::key())->json('data');
    $this->postJson(Api::url($this->ws, "tasks/{$this->shared['id']}/projects"), ['project_id' => $this->secret['id'], 'section_id' => $this->secretSection], Api::key())->assertOk();
    $this->actingAs(Api::user($this->t['member']));
});

describe('M1.1 hardening (reviews)', function () {
    it('never tells which private projects a task is also in — not in the task, not in a 409', function () {
        $url = Api::url($this->ws, "tasks/{$this->shared['id']}");

        expect($this->getJson($url)->assertOk()->json('data.projects.*.project_id'))->toBe([$this->open['id']]);
        $this->patchJson($url, ['title' => 'x'], Api::ifMatch(1))->assertOk();
        expect($this->patchJson($url, ['title' => 'y'], Api::ifMatch(1))->assertStatus(409)->json('current.projects.*.project_id'))->toBe([$this->open['id']]);

        $this->actingAs(Api::user($this->t['member2']));
        expect($this->getJson($url)->json('data.projects'))->toHaveCount(2);
    });

    it('answers a section of an invisible project with 404, not with "section of another project"', function () {
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'project_id' => $this->open['id'], 'section_id' => $this->secretSection], Api::key())
            ->assertNotFound();
    });

    it('does not let a refused user probe workspace membership through the assignee', function () {
        $this->actingAs(Api::user($this->t['guest']))
            ->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'project_id' => $this->open['id'], 'section_id' => $this->openSections[0]['id'], 'assignee_sub' => 'sub-nobody'], Api::key())
            ->assertNotFound();
    });

    it('only assigns a project task to someone who can see the project', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $secretOnly = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'S', 'project_id' => $this->secret['id'], 'section_id' => $this->secretSection], Api::key())->json('data');

        $this->patchJson(Api::url($this->ws, "tasks/{$secretOnly['id']}"), ['assignee_sub' => $this->t['member']], Api::ifMatch(1))
            ->assertStatus(422)->assertJsonPath('code', 'assignee_cannot_see');
        $this->patchJson(Api::url($this->ws, "tasks/{$secretOnly['id']}"), ['assignee_sub' => $this->t['admin']], Api::ifMatch(1))->assertOk();
    });

    it('keeps a task in a project the user can see: removing it from the last visible one is refused', function () {
        // For member, Open is the only visible project of Shared (Secret is hidden).
        $this->deleteJson(Api::url($this->ws, "tasks/{$this->shared['id']}/projects/{$this->open['id']}"))
            ->assertStatus(422)->assertJsonPath('code', 'last_project');
    });

    it('undoes "remove from project": same section, same position', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $before = $this->getJson(Api::url($this->ws, "tasks/{$this->shared['id']}"))->json('data.projects');

        $undo = $this->deleteJson(Api::url($this->ws, "tasks/{$this->shared['id']}/projects/{$this->secret['id']}"))->assertOk()->json('undo_token');
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->shared['id']}"))->json('data.projects'))->toHaveCount(1);

        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->shared['id']}"))->json('data.projects'))->toEqual($before);
    });

    it('does not let an old Undo bring back a later deletion of the same task', function () {
        $url = Api::url($this->ws, "tasks/{$this->shared['id']}");
        $old = $this->deleteJson($url)->assertOk()->json('undo_token');
        $this->postJson("{$url}/restore", [], Api::key())->assertOk();
        $this->deleteJson($url)->assertOk();

        $this->postJson("/api/v1/undo/{$old}")->assertStatus(410)->assertJsonPath('code', 'undo_expired');
        $this->getJson($url)->assertNotFound();
    });

    it('refuses restore and "add to project" to those who may not edit (403, visible)', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->open['id'], $this->t['guest'], 'commenter');
        $url = Api::url($this->ws, "tasks/{$this->shared['id']}");
        $this->deleteJson($url)->assertOk();

        $this->actingAs(Api::user($this->t['guest']))->postJson("{$url}/restore", [], Api::key())->assertForbidden();
        $this->actingAs(Api::user($this->t['member']))->postJson("{$url}/restore", [], Api::key())->assertOk();

        $viewerProject = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Viewed'], Api::key())->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $viewerProject['id'], $this->t['member2'], 'viewer');
        $this->actingAs(Api::user($this->t['member2']))
            ->postJson("{$url}/projects", ['project_id' => $viewerProject['id']], Api::key())->assertForbidden();
    });

    it('shows nothing a user may not see through the models by default (ADR-0003 scope)', function () {
        $hidden = Api::inScope($this->ws, $this->t['member'], function (): array {
            app()->instance(WorkspaceContext::class, WorkspaceContext::scoped($this->t['member'], $this->ws['id'], 'member'));
            $result = [
                Project::query()->pluck('name')->sort()->values()->all(),
                Task::query()->whereKey($this->shared['id'])->exists(),
            ];
            app()->forgetInstance(WorkspaceContext::class);

            return $result;
        }, 'member');

        expect($hidden[0])->toBe(['Open'])->and($hidden[1])->toBeTrue();
        expect(Task::query()->count())->toBe(0); // no context at all: nothing
    });

    it('serialises moves and inserts within a project: both wait for the list lock', function () {
        // A project this test's own transaction has not locked yet (no task was placed through the API).
        $quiet = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Quiet'], Api::key())->json('data');
        $section = $this->postJson(Api::url($this->ws, "projects/{$quiet['id']}/sections"), ['name' => 'S'], Api::key())->json('data.id');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine'], Api::key())->json('data');
        Api::inScope($this->ws, $this->t['member'], fn () => DB::table('project_tasks')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $quiet['id'],
            'task_id' => $task['id'], 'section_id' => $section, 'position' => 'a0', 'created_at' => now(), 'updated_at' => now(),
        ]));
        $key = 'venttask:list:project:'.$quiet['id'];

        // Another connection holds the list lock, as a concurrent move would.
        $other = DB::connection('pgsql_owner');
        $other->statement("set lock_timeout = '2s'");
        $other->select('select pg_advisory_lock(hashtext(?))', [$key]);
        try {
            DB::statement("set local lock_timeout = '200ms'");
            $move = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/move"), ['project_id' => $quiet['id'], 'section_id' => $section]);
            $insert = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'project_id' => $quiet['id'], 'section_id' => $section], Api::key());
        } finally {
            $other->select('select pg_advisory_unlock(hashtext(?))', [$key]);
            $other->statement('reset lock_timeout');
            DB::statement("set local lock_timeout = '0'");
        }

        // Without the lock both would have gone through while the other writer was mid-way.
        expect($move->status())->toBe(500)->and($insert->status())->toBe(500)
            ->and($move->exception?->getMessage())->toContain('lock timeout');
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/move"), ['project_id' => $quiet['id'], 'section_id' => $section])->assertOk();
    });
});
