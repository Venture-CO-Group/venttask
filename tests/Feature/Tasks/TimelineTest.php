<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.5 (Figma 167:26618, dev notes 1–5): the Timeline. The board answer carries each task's blockers
 * within the project (`blocked_by`) for the dependency arrows — never a task the board does not show;
 * dates move with If-Match like any task write and an all-day date never shifts with a time zone.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->assertCreated()->json('data');
    $this->section = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections.0.id');
    $this->make = fn (string $title, array $with = []) => $this->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'project_id' => $this->project['id'], 'section_id' => $this->section, ...$with], Api::key())->assertCreated()->json('data');
    $this->board = fn () => collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->assertOk()->json('data'))->keyBy('id');
    $this->deps = fn (array $task, array $ids) => $this->putJson(Api::url($this->ws, "tasks/{$task['id']}/dependencies"), ['blocker_ids' => $ids])->assertOk();
});

describe('dependency arrows — M7.5', function () {
    it('lists the blockers placed in this project, done ones too, in blocked_by', function () {
        $a = ($this->make)('Wireframes', ['start_on' => '2026-12-01', 'due_on' => '2026-12-04']);
        $b = ($this->make)('Visual design', ['start_on' => '2026-12-03', 'due_on' => '2026-12-09']);
        $c = ($this->make)('Sign-off', ['due_on' => '2026-12-10']);
        ($this->deps)($b, [$a['id']]);
        ($this->deps)($c, [$a['id'], $b['id']]);
        $this->patchJson(Api::url($this->ws, "tasks/{$a['id']}"), ['completed' => true], Api::ifMatch($a['version']))->assertOk();

        $board = ($this->board)();
        expect($board[$a['id']]['blocked_by'])->toBe([])
            ->and($board[$b['id']]['blocked_by'])->toBe([$a['id']])
            ->and(collect($board[$c['id']]['blocked_by'])->sort()->values()->all())->toBe(collect([$a['id'], $b['id']])->sort()->values()->all());
    });

    it('never names a blocker the board does not show: another project, a private task, a deleted one', function () {
        $task = ($this->make)('Build');
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Elsewhere'], Api::key())->json('data');
        $elsewhere = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Elsewhere', 'project_id' => $other['id']], Api::key())->assertCreated()->json('data');
        $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine only'], Api::key())->assertCreated()->json('data');
        $gone = ($this->make)('Gone');
        ($this->deps)($task, [$elsewhere['id'], $private['id'], $gone['id']]);
        $this->deleteJson(Api::url($this->ws, "tasks/{$gone['id']}"))->assertOk();

        expect(($this->board)()[$task['id']]['blocked_by'])->toBe([]);

        // Someone else in the project never learns the private blocker's id either.
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'viewer');
        $this->actingAs(Api::user($this->t['member2']));
        $json = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->assertOk()->getContent();
        expect($json)->not->toContain($private['id'])->not->toContain($elsewhere['id']);
    });

    it('reads the arrows with a constant number of queries, however many dependencies (no N+1)', function () {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            ($this->board)();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $first = ($this->make)('First');
        $second = ($this->make)('Second');
        ($this->deps)($second, [$first['id']]);
        $small = $count();

        $previous = $second;
        for ($i = 0; $i < 12; $i++) {
            $next = ($this->make)("Step {$i}");
            ($this->deps)($next, [$previous['id'], $first['id']]);
            $previous = $next;
        }
        expect($count())->toBe($small);
    });
});

describe('moving dates — M7.5', function () {
    it('moves and resizes a bar with If-Match; a stale version is 409 with the current task', function () {
        $task = ($this->make)('Frontend build', ['start_on' => '2026-12-08', 'due_on' => '2026-12-12']);
        $moved = $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['start_on' => '2026-12-09', 'due_on' => '2026-12-13'], Api::ifMatch($task['version']))
            ->assertOk()->assertJsonPath('data.start_on', '2026-12-09')->assertJsonPath('data.due_on', '2026-12-13')->json('data');

        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['due_on' => '2026-12-20'], Api::ifMatch($task['version']))
            ->assertStatus(409)->assertJsonPath('current.due_on', '2026-12-13');
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['due_on' => '2026-12-15'], Api::ifMatch($moved['version']))
            ->assertOk()->assertJsonPath('data.start_on', '2026-12-09')->assertJsonPath('data.due_on', '2026-12-15');
    });

    it('refuses a date move to someone without edit rights', function () {
        $task = ($this->make)('Locked', ['start_on' => '2026-12-01', 'due_on' => '2026-12-04']);
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'commenter');
        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['start_on' => '2026-12-02', 'due_on' => '2026-12-05'], Api::ifMatch($task['version']))->assertForbidden();
    });

    it('keeps an all-day range on the same days in every time zone', function (string $zone) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);

        $task = ($this->make)('Range', ['start_on' => '2026-03-28', 'due_on' => '2026-03-30']); // across the EU DST change
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['start_on' => '2026-03-29', 'due_on' => '2026-03-31'], Api::ifMatch($task['version']))->assertOk();
        $row = ($this->board)()[$task['id']];

        expect([$row['start_on'], $row['due_on'], $row['due_at']])->toBe(['2026-03-29', '2026-03-31', null]);
        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);
    })->with(['Europe/Budapest', 'UTC', 'America/Mexico_City']);
});

describe('the page and its zoom — M7.5', function () {
    it('opens the timeline view; without it in the plan the page falls back to the list', function () {
        $url = "/w/{$this->ws['slug']}/p/{$this->project['id']}/timeline";
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->component('Project/Show')->where('view', 'timeline')->where('timelineEnabled', true));
        config(['venttask.default_entitlements' => [...config('venttask.default_entitlements'), 'views.timeline' => false]]);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('view', 'list')->where('timelineEnabled', false));
    });

    it('is 404 for a private project to an outsider', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $this->get("/w/{$this->ws['slug']}/p/{$private['id']}/timeline")->assertNotFound();
    });

    it('keeps the zoom in my view preferences (a closed set)', function () {
        $url = Api::url($this->ws, "projects/{$this->project['id']}/view-preferences");
        $this->putJson($url, ['zoom' => 'month'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.zoom', 'month');
        $this->putJson($url, ['zoom' => 'year'])->assertUnprocessable();
        $this->putJson($url, ['zoom' => 'week', 'timeline_group' => 'assignee'])->assertOk();
        $this->getJson($url)->assertJsonPath('data.timeline_group', 'assignee');
        $this->putJson($url, ['timeline_group' => 'priority'])->assertUnprocessable();
    });
});
