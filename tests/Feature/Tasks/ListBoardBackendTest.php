<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->pluck('id', 'name')->all();
    $this->tasks = array_map(fn (string $title) => $this->postJson(Api::url($this->ws, 'tasks'), [
        'title' => $title, 'project_id' => $this->project['id'], 'section_id' => $this->sections['To do'],
    ], Api::key())->json('data'), ['A', 'B', 'C']);
    $this->ids = array_column($this->tasks, 'id');
});

function bulk(object $test, string $action, array $ids, ?array $value = null)
{
    return $test->postJson(Api::url($test->ws, 'tasks/bulk'), ['action' => $action, 'task_ids' => $ids, ...($value === null ? [] : ['value' => $value])], Api::key());
}

function taskOf(object $test, string $id): array
{
    return $test->getJson(Api::url($test->ws, "tasks/{$id}"))->json('data');
}

describe('M1.2 backend', function () {
    it('reopens a task dragged out of the done column', function () {
        $id = $this->ids[0];
        $this->postJson(Api::url($this->ws, "tasks/{$id}/move"), ['project_id' => $this->project['id'], 'section_id' => $this->sections['Done']], Api::key())
            ->assertOk()->assertJsonPath('data.completed', true);
        $this->postJson(Api::url($this->ws, "tasks/{$id}/move"), ['project_id' => $this->project['id'], 'section_id' => $this->sections['In progress']], Api::key())
            ->assertOk()->assertJsonPath('data.completed', false)->assertJsonPath('data.version', 3);
    });

    it('applies a bulk change to every task and one Undo restores them all', function (string $action, array $value, Closure $check, Closure $original) {
        if (($value['assignee_sub'] ?? null) === 'ME') {
            $value['assignee_sub'] = $this->t['member'];
        }
        $result = bulk($this, $action, $this->ids, $value)->assertOk()->assertJsonPath('data.count', 3);
        foreach ($this->ids as $id) {
            $check(taskOf($this, $id), $this);
        }

        $this->postJson('/api/v1/undo/'.$result->json('undo_token'))->assertOk();
        foreach ($this->ids as $id) {
            $original(taskOf($this, $id), $this);
        }
    })->with([
        'assign' => ['assign', ['assignee_sub' => 'ME'], fn ($t, $test) => expect($t['assignee_sub'])->toBe($test->t['member']), fn ($t) => expect($t['assignee_sub'])->toBeNull()],
        'due' => ['due', ['due_on' => '2026-12-24'], fn ($t) => expect($t['due_on'])->toBe('2026-12-24'), fn ($t) => expect($t['due_on'])->toBeNull()],
        'priority' => ['priority', ['priority' => 'urgent'], fn ($t) => expect($t['priority'])->toBe('urgent'), fn ($t) => expect($t['priority'])->toBe('none')],
        'complete' => ['complete', ['completed' => true], fn ($t) => expect($t['completed'])->toBeTrue(), fn ($t) => expect($t['completed'])->toBeFalse()],
    ]);

    it('moves in bulk to another section and undoes to the exact old places', function () {
        $before = array_map(fn ($id) => taskOf($this, $id)['projects'][0], $this->ids);
        $undo = bulk($this, 'move', $this->ids, ['project_id' => $this->project['id'], 'section_id' => $this->sections['Done']])->assertOk()->json('undo_token');
        foreach ($this->ids as $id) {
            expect(taskOf($this, $id))->toMatchArray(['completed' => true])
                ->and(taskOf($this, $id)['projects'][0]['section_id'])->toBe($this->sections['Done']);
        }

        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect(array_map(fn ($id) => taskOf($this, $id)['projects'][0], $this->ids))->toEqual($before);
        expect(taskOf($this, $this->ids[0])['completed'])->toBeFalse();
    });

    it('deletes in bulk with one Undo', function () {
        $undo = bulk($this, 'delete', $this->ids)->assertOk()->json('undo_token');
        foreach ($this->ids as $id) {
            $this->getJson(Api::url($this->ws, "tasks/{$id}"))->assertNotFound();
        }
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        foreach ($this->ids as $id) {
            $this->getJson(Api::url($this->ws, "tasks/{$id}"))->assertOk();
        }
    });

    it('is all or nothing: one task the user may not change rolls the whole bulk back', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Not yours'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member']));

        bulk($this, 'priority', [...$this->ids, $private['id']], ['priority' => 'high'])->assertNotFound();
        expect(taskOf($this, $this->ids[0])['priority'])->toBe('none');
    });

    it('validates the bulk request', function () {
        bulk($this, 'explode', $this->ids, [])->assertStatus(422)->assertJsonValidationErrors(['action']);
        bulk($this, 'priority', [], ['priority' => 'high'])->assertStatus(422)->assertJsonValidationErrors(['task_ids']);
        bulk($this, 'priority', $this->ids, ['priority' => 'high', 'completed' => true])->assertStatus(422)->assertJsonValidationErrors(['value.completed']);
    });

    it('remembers filter, sort and group per person and per project', function () {
        $url = Api::url($this->ws, "projects/{$this->project['id']}/view-preferences");
        $this->getJson($url)->assertOk()->assertExactJson(['data' => []]);

        $prefs = ['filter' => ['mine' => true, 'status' => 'open'], 'sort' => ['field' => 'due', 'dir' => 'asc'], 'group' => 'section', 'collapsed' => [$this->sections['Done']], 'board_scroll' => 320];
        expect($this->putJson($url, $prefs)->assertOk()->json('data'))->toEqual($prefs);
        expect($this->getJson($url)->json('data'))->toEqual($prefs);

        $this->actingAs(Api::user($this->t['member2']))->getJson($url)->assertExactJson(['data' => []]);
        $this->putJson($url, ['filter' => ['secret' => 1]])->assertStatus(422);
    });

    it('stores a WIP limit on a section', function () {
        $this->patchJson(Api::url($this->ws, "sections/{$this->sections['In progress']}"), ['wip_limit' => 3])->assertOk()->assertJsonPath('data.wip_limit', 3);
        $sections = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->keyBy('name');
        expect($sections['In progress']['wip_limit'])->toBe(3)->and($sections['To do']['wip_limit'])->toBeNull();
    });

    it('lists the workspace members for pickers; a guest sees only themself', function () {
        $members = collect($this->getJson(Api::url($this->ws, 'members'))->assertOk()->json('data'));
        expect($members)->toHaveCount(5)->and($members->pluck('sub'))->toContain($this->t['guest']);

        $this->actingAs(Api::user($this->t['guest']))->getJson(Api::url($this->ws, 'members'))->assertJsonPath('data.*.sub', [$this->t['guest']]);
    });

    it('renders the project page with its view, and the sidebar projects with open counts', function () {
        $this->get("/w/{$this->ws['slug']}/p/{$this->project['id']}/board")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Project/Show')
                ->where('view', 'board')
                ->where('project.id', $this->project['id'])
                ->where('workspace.slug', $this->ws['slug'])
                ->where('shell.projects.0.id', $this->project['id'])
                ->where('shell.projects.0.open', 5));
    });

    it('does not let a bulk Undo overwrite what someone changed in between (409, nothing undone)', function () {
        $undo = bulk($this, 'assign', $this->ids, ['assignee_sub' => $this->t['member']])->assertOk()->json('undo_token');
        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, "tasks/{$this->ids[1]}"), ['priority' => 'high'], Api::ifMatch(taskOf($this, $this->ids[1])['version']))->assertOk();
        $this->actingAs(Api::user($this->t['member']));

        $this->postJson("/api/v1/undo/{$undo}")->assertStatus(409)->assertJsonPath('code', 'undo_conflict');
        expect(taskOf($this, $this->ids[0])['assignee_sub'])->toBe($this->t['member'])
            ->and(taskOf($this, $this->ids[1])['priority'])->toBe('high');
    });

    it('undoes a bulk reopen with the original completion time and person', function () {
        $id = $this->ids[0];
        $this->actingAs(Api::user($this->t['member2']));
        $done = $this->patchJson(Api::url($this->ws, "tasks/{$id}"), ['completed' => true], Api::ifMatch(1))->assertOk()->json('data');
        $this->actingAs(Api::user($this->t['member']));
        $this->travel(2)->days();

        $undo = bulk($this, 'complete', [$id], ['completed' => false])->assertOk()->json('undo_token');
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();

        expect(taskOf($this, $id))->toMatchArray(['completed' => true, 'completed_by' => $this->t['member2'], 'completed_at' => $done['completed_at']]);
    });

    it('re-checks the project role when undoing a bulk move', function () {
        $undo = bulk($this, 'move', [$this->ids[0]], ['project_id' => $this->project['id'], 'section_id' => $this->sections['In progress']])->assertOk()->json('undo_token');
        // member is project admin as creator; demote by making the project private and the member a viewer.
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->update(['role' => 'viewer']));

        $this->postJson("/api/v1/undo/{$undo}")->assertForbidden();
    });

    it('stores the largest valid preferences without hitting the size check (422 above, never 500)', function () {
        $url = Api::url($this->ws, "projects/{$this->project['id']}/view-preferences");
        $max = [
            'filter' => [
                'mine' => true, 'week' => true, 'overdue' => true, 'status' => 'open', 'assignees' => array_fill(0, 20, str_repeat('s', 64)),
                'labels' => array_fill(0, 10, '01JAAAAAAAAAAAAAAAAAAAAAAA'),
                'fields' => array_combine(array_map(fn (int $i): string => '01JAAAAAAAAAAAAAAAAAAAAAA'.$i, range(0, 4)), array_fill(0, 5, str_repeat('v', 64))),
            ],
            'sort' => ['field' => 'field:01JAAAAAAAAAAAAAAAAAAAAAAA', 'dir' => 'desc'], 'group' => 'assignee', 'board_scroll' => 100000,
            'collapsed' => array_fill(0, 50, '01JAAAAAAAAAAAAAAAAAAAAAAA'),
        ];
        $this->putJson($url, $max)->assertOk();
        $this->putJson($url, [...$max, 'collapsed' => array_fill(0, 51, '01JAAAAAAAAAAAAAAAAAAAAAAA')])->assertStatus(422);
        $this->putJson($url, ['sort' => ['field' => 'field:nope', 'dir' => 'asc']])->assertStatus(422);
        $this->putJson($url, ['filter' => ['fields' => ['not-an-id' => 'x']]])->assertStatus(422);
        $this->putJson($url, ['filter' => ['labels' => array_fill(0, 11, '01JAAAAAAAAAAAAAAAAAAAAAAA')]])->assertStatus(422);
    });
});
