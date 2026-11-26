<?php

declare(strict_types=1);

use App\Modules\Tasks\Application\Actions\PurgeTrash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->pluck('id', 'name')->all();
    $this->todo = $this->sections['To do'];
});

function task(object $test, array $body): array
{
    return $test->postJson(Api::url($test->ws, 'tasks'), $body, Api::key())->assertCreated()->json('data');
}

function boardTitles(object $test, string $projectId, ?string $sectionId = null): array
{
    return collect($test->getJson(Api::url($test->ws, "projects/{$projectId}/tasks"))->assertOk()->json('data'))
        ->when($sectionId !== null, fn ($c) => $c->where('section_id', $sectionId))
        ->pluck('title')->values()->all();
}

describe('tasks — M1.1', function () {
    it('creates a task in a project section and returns it with its place and version', function () {
        $task = task($this, ['title' => 'Write copy', 'project_id' => $this->project['id'], 'section_id' => $this->todo, 'priority' => 'high']);

        expect($task)->toMatchArray(['title' => 'Write copy', 'priority' => 'high', 'version' => 1, 'completed' => false, 'role' => 'admin'])
            ->and($task['projects'][0])->toMatchArray(['project_id' => $this->project['id'], 'project_name' => 'Launch', 'section_id' => $this->todo, 'section_name' => 'To do']);
        expect(boardTitles($this, $this->project['id'], $this->todo))->toBe(['Drag me to In progress', 'Add your first real task', 'Write copy']);
    });

    it('validates the title and the one-kind due date', function () {
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => str_repeat('x', 501), 'project_id' => $this->project['id'], 'due_on' => '2026-12-01', 'due_at' => '2026-12-01T09:00:00Z'], Api::key())
            ->assertStatus(422)->assertJsonValidationErrors(['title', 'due_on']);
    });

    it('rejects a section of another project and an assignee from outside the workspace', function () {
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other', 'template' => 'kanban'], Api::key())->json('data');
        $otherSection = $this->getJson(Api::url($this->ws, "projects/{$other['id']}/tasks"))->json('sections.0.id');

        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'project_id' => $this->project['id'], 'section_id' => $otherSection], Api::key())
            ->assertStatus(422)->assertJsonPath('code', 'section_outside_project');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'assignee_sub' => 'sub-nobody'], Api::key())
            ->assertStatus(422)->assertJsonPath('code', 'assignee_not_member');
    });

    it('inserts between two tasks with one write and keeps the others untouched', function () {
        $a = task($this, ['title' => 'A', 'project_id' => $this->project['id'], 'section_id' => $this->sections['In progress']]);
        $b = task($this, ['title' => 'B', 'project_id' => $this->project['id'], 'section_id' => $this->sections['In progress']]);
        $positionsBefore = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('project_tasks')->orderBy('id')->pluck('position', 'task_id')->all());

        $c = task($this, ['title' => 'C', 'project_id' => $this->project['id'], 'section_id' => $this->sections['In progress'], 'after_id' => $a['id']]);

        expect(boardTitles($this, $this->project['id'], $this->sections['In progress']))->toBe(['A', 'C', 'B']);
        $positionsAfter = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('project_tasks')->orderBy('id')->pluck('position', 'task_id')->all());
        unset($positionsAfter[$c['id']]);
        expect($positionsAfter)->toBe($positionsBefore);
    });

    it('keeps a correct order when two people move into the same gap from stale screens', function () {
        $section = $this->sections['In progress'];
        [$a, $b, $x, $y] = array_map(fn ($t) => task($this, ['title' => $t, 'project_id' => $this->project['id'], 'section_id' => $section]), ['A', 'B', 'X', 'Y']);

        // Both clients saw "A, B" and drop right after A.
        $this->postJson(Api::url($this->ws, "tasks/{$x['id']}/move"), ['project_id' => $this->project['id'], 'section_id' => $section, 'after_id' => $a['id']])->assertOk();
        $this->postJson(Api::url($this->ws, "tasks/{$y['id']}/move"), ['project_id' => $this->project['id'], 'section_id' => $section, 'after_id' => $a['id']])->assertOk();

        expect(boardTitles($this, $this->project['id'], $section))->toBe(['A', 'Y', 'X', 'B']);
        $positions = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('project_tasks')->where('section_id', $section)->pluck('position')->all());
        expect(count(array_unique($positions)))->toBe(4);
    });

    it('moves across sections, and moving into the done column completes the task', function () {
        $task = task($this, ['title' => 'Ship', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);

        $moved = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/move"), ['project_id' => $this->project['id'], 'section_id' => $this->sections['Done']])
            ->assertOk()->json('data');

        expect($moved['completed'])->toBeTrue()->and($moved['version'])->toBe(2)
            ->and(boardTitles($this, $this->project['id'], $this->sections['Done']))->toBe(['Ship']);
    });

    it('keeps one task in several projects, each with its own section and order', function () {
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Marketing', 'template' => 'kanban'], Api::key())->json('data');
        $otherDoing = $this->getJson(Api::url($this->ws, "projects/{$other['id']}/tasks"))->json('sections.1.id');
        $task = task($this, ['title' => 'Shared', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);

        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/projects"), ['project_id' => $other['id'], 'section_id' => $otherDoing], Api::key())->assertOk()
            ->assertJsonCount(2, 'data.projects');

        expect(boardTitles($this, $other['id'], $otherDoing))->toBe(['Shared'])
            ->and(boardTitles($this, $this->project['id'], $this->todo))->toContain('Shared');

        $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/projects/{$other['id']}"))->assertOk()->assertJsonCount(1, 'data.projects');
        $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/projects/{$this->project['id']}"))->assertStatus(422)->assertJsonPath('code', 'last_project');
    });

    it('updates with If-Match: none 428, stale 409 with the current task', function () {
        $task = task($this, ['title' => 'Draft', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $url = Api::url($this->ws, "tasks/{$task['id']}");

        $this->patchJson($url, ['title' => 'x'])->assertStatus(428)->assertJsonPath('code', 'if_match_required');
        $this->patchJson($url, ['title' => 'Final'], Api::ifMatch(1))->assertOk()->assertJsonPath('data.version', 2)->assertHeader('ETag', '"2"');
        $this->patchJson($url, ['title' => 'Overwrite'], Api::ifMatch(1))
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('current.title', 'Final')
            ->assertJsonPath('current.version', 2);
    });

    it('completes and reopens a task', function () {
        $task = task($this, ['title' => 'Do it', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $url = Api::url($this->ws, "tasks/{$task['id']}");

        $this->patchJson($url, ['completed' => true], Api::ifMatch(1))->assertOk()
            ->assertJsonPath('data.completed', true)->assertJsonPath('data.completed_by', $this->t['member']);
        $this->patchJson($url, ['completed' => false], Api::ifMatch(2))->assertOk()
            ->assertJsonPath('data.completed', false)->assertJsonPath('data.completed_at', null);
    });

    it('counts subtasks on the parent, keeps them out of projects and orders them', function () {
        $parent = task($this, ['title' => 'Parent', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $one = task($this, ['title' => 'One', 'parent_id' => $parent['id']]);
        $two = task($this, ['title' => 'Two', 'parent_id' => $parent['id']]);
        task($this, ['title' => 'Zero', 'parent_id' => $parent['id'], 'before_id' => $one['id']]);
        $this->patchJson(Api::url($this->ws, "tasks/{$two['id']}"), ['completed' => true], Api::ifMatch(1))->assertOk();

        $this->getJson(Api::url($this->ws, "tasks/{$parent['id']}"))->assertJsonPath('data.subtasks', ['total' => 3, 'done' => 1]);
        $board = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))->firstWhere('id', $parent['id']);
        expect($board['subtasks'])->toBe(['total' => 3, 'done' => 1])
            ->and($this->getJson(Api::url($this->ws, "tasks/{$parent['id']}/subtasks"))->json('data.*.title'))->toBe(['Zero', 'One', 'Two']);

        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'parent_id' => $parent['id'], 'project_id' => $this->project['id'], 'section_id' => $this->todo], Api::key())
            ->assertStatus(422)->assertJsonValidationErrors(['project_id']);
        $this->postJson(Api::url($this->ws, "tasks/{$one['id']}/projects"), ['project_id' => $this->project['id']], Api::key())
            ->assertStatus(422)->assertJsonPath('code', 'subtask_in_project');

        $this->postJson(Api::url($this->ws, "tasks/{$two['id']}/move"), ['before_id' => $one['id']])->assertOk();
        expect($this->getJson(Api::url($this->ws, "tasks/{$parent['id']}/subtasks"))->json('data.*.title'))->toBe(['Zero', 'Two', 'One']);
    });

    it('trashes a task with its subtasks, undo brings both back, restore from the trash too', function () {
        $parent = task($this, ['title' => 'Parent', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $child = task($this, ['title' => 'Child', 'parent_id' => $parent['id']]);

        $undo = $this->deleteJson(Api::url($this->ws, "tasks/{$parent['id']}"))->assertOk()->json('undo_token');
        $this->getJson(Api::url($this->ws, "tasks/{$parent['id']}"))->assertNotFound();
        $this->getJson(Api::url($this->ws, "tasks/{$child['id']}"))->assertNotFound();
        expect($this->getJson(Api::url($this->ws, 'trash'))->json('tasks.*.title'))->toBe(['Parent']);
        expect(boardTitles($this, $this->project['id']))->not->toContain('Parent');

        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        $this->getJson(Api::url($this->ws, "tasks/{$child['id']}"))->assertOk();

        $this->deleteJson(Api::url($this->ws, "tasks/{$parent['id']}"))->assertOk();
        $this->postJson(Api::url($this->ws, "tasks/{$parent['id']}/restore"), [], Api::key())->assertOk();
        $this->getJson(Api::url($this->ws, "tasks/{$child['id']}"))->assertOk();
    });

    it('will not restore a subtask whose parent is still in the trash', function () {
        $parent = task($this, ['title' => 'Parent', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $child = task($this, ['title' => 'Child', 'parent_id' => $parent['id']]);
        $this->deleteJson(Api::url($this->ws, "tasks/{$child['id']}"))->assertOk();
        $this->deleteJson(Api::url($this->ws, "tasks/{$parent['id']}"))->assertOk();

        $this->postJson(Api::url($this->ws, "tasks/{$child['id']}/restore"), [], Api::key())->assertStatus(422)->assertJsonPath('code', 'parent_deleted');
    });

    it('purges the trash after 30 days; a purged project takes the tasks only it had', function () {
        $shared = task($this, ['title' => 'Shared', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Keep'], Api::key())->json('data');
        $this->postJson(Api::url($this->ws, "tasks/{$shared['id']}/projects"), ['project_id' => $other['id']], Api::key())->assertOk();
        $only = task($this, ['title' => 'Only here', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $trashed = task($this, ['title' => 'Old', 'project_id' => $other['id']]);
        $this->deleteJson(Api::url($this->ws, "tasks/{$trashed['id']}"))->assertOk();
        $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();

        $counts = app(PurgeTrash::class)->workspace($this->ws['id'], now()->addDays(31));

        // "Only here" and the two kanban sample tasks go with the project; "Shared" stays in Keep.
        expect($counts)->toBe(['projects' => 1, 'project_only_tasks' => 3, 'tasks' => 1]);
        $audit = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('audit_logs')->where('action', 'trash.purged')->first());
        expect($audit->actor_sub)->toBe(PurgeTrash::ACTOR)
            ->and(json_decode((string) $audit->after, true)['project_ids'])->toBe([$this->project['id']]);
        $this->getJson(Api::url($this->ws, "tasks/{$shared['id']}"))->assertOk()->assertJsonCount(1, 'data.projects');
        $this->getJson(Api::url($this->ws, "tasks/{$only['id']}"))->assertNotFound();

        $recent = app(PurgeTrash::class)->workspace($this->ws['id'], now()->subDays(30));
        expect($recent)->toBe(['projects' => 0, 'project_only_tasks' => 0, 'tasks' => 0]);
    });

    it('stores an all-day due date as a date and a timed one in UTC, whatever the time zone', function (string $zone) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);

        $allDay = task($this, ['title' => 'All day', 'due_on' => '2026-12-01']);
        $timed = task($this, ['title' => 'Timed', 'due_at' => '2026-12-01T00:30:00+01:00']);

        expect($this->getJson(Api::url($this->ws, "tasks/{$allDay['id']}"))->json('data.due_on'))->toBe('2026-12-01')
            ->and($this->getJson(Api::url($this->ws, "tasks/{$timed['id']}"))->json('data.due_at'))->toBe('2026-11-30T23:30:00Z');
        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);
    })->with(['Europe/Budapest', 'UTC', 'America/Mexico_City']);

    it('audits task writes and records an outbox event for each', function () {
        $task = task($this, ['title' => 'Audited', 'project_id' => $this->project['id'], 'section_id' => $this->todo]);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['title' => 'Renamed'], Api::ifMatch(1))->assertOk();

        [$audit, $before] = Api::inScope($this->ws, $this->t['member'], function () use ($task): array {
            $rows = DB::table('audit_logs')->where('subject_id', $task['id'])->orderBy('created_at')->orderBy('id')->get();

            return [$rows->pluck('action')->all(), json_decode((string) $rows->last()->before, true)];
        });
        expect($audit)->toBe(['task.created', 'task.updated'])->and($before)->toBe(['title' => 'Audited']);
        expect(DB::table('outbox')->where('payload', 'like', '%'.$task['id'].'%')->count())->toBe(2);
    });
});
