<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M3.5 (spec 8.1, 8.4; Figma 114:5098): repeating tasks — the next instance when the task is
 * completed, once per occurrence — and "waits on" between tasks.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->assertCreated()->json('data');
    $this->sections = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections');
});

function repeating(object $test, array $with = [], string $rule = 'FREQ=WEEKLY;BYDAY=WE'): array
{
    $task = $test->postJson(Api::url($test->ws, 'tasks'), ['title' => 'Weekly report', 'project_id' => $test->project['id'], 'section_id' => $test->sections[0]['id'], 'due_on' => '2026-11-25', ...$with], Api::key())->assertCreated()->json('data');

    return $test->patchJson(Api::url($test->ws, "tasks/{$task['id']}"), ['recurrence' => $rule], Api::ifMatch($task['version']))->assertOk()->json('data');
}

function tasksTitled(object $test, string $title): Collection
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('tasks')->where('title', $title)->whereNull('parent_id')->orderBy('id')->get());
}

describe('repeating tasks — M3.5', function () {
    it('creates the next instance when completed: new due date, description, open subtasks, same project — no comments', function () {
        $task = repeating($this, ['assignee_sub' => $this->t['member'], 'start_on' => '2026-11-23']);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Numbers first']]]]]], Api::ifMatchDescription($task['version'], 1))->assertOk();
        $sub = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Collect numbers', 'parent_id' => $task['id']], Api::key())->json('data');
        $this->patchJson(Api::url($this->ws, "tasks/{$sub['id']}"), ['completed' => true], Api::ifMatch(1))->assertOk();
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Done early']]]]]], Api::key())->assertCreated();

        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['completed' => true], Api::ifMatch($task['version'] + 1))->assertOk()->assertJsonPath('data.completed', true);

        $all = tasksTitled($this, 'Weekly report');
        expect($all)->toHaveCount(2);
        $next = $this->getJson(Api::url($this->ws, "tasks/{$all[1]->id}"))->assertOk()->json('data');
        expect($next)->toMatchArray(['completed' => false, 'due_on' => '2026-12-02', 'start_on' => '2026-11-30', 'assignee_sub' => $this->t['member'], 'recurrence' => 'FREQ=WEEKLY;BYDAY=WE', 'comments' => 0])
            ->and($next['description']['content'][0]['content'][0]['text'])->toBe('Numbers first')
            ->and($next['projects'][0])->toMatchArray(['project_id' => $this->project['id'], 'section_id' => $this->sections[0]['id']])
            ->and($next['subtasks'])->toBe(['total' => 1, 'done' => 0]);
    });

    it('never duplicates: a double click, a retry, or completing again after reopening', function () {
        $task = repeating($this);
        $url = Api::url($this->ws, "tasks/{$task['id']}");
        $this->patchJson($url, ['completed' => true], Api::ifMatch($task['version']))->assertOk();
        $this->patchJson($url, ['completed' => true], Api::ifMatch($task['version']))->assertStatus(409); // the second click's stale version
        $this->patchJson($url, ['completed' => true], Api::ifMatch($task['version'] + 1))->assertOk();     // already completed: nothing new
        $this->patchJson($url, ['completed' => false], Api::ifMatch($task['version'] + 2))->assertOk();
        $this->patchJson($url, ['completed' => true], Api::ifMatch($task['version'] + 3))->assertOk();      // the same occurrence again

        expect(tasksTitled($this, 'Weekly report'))->toHaveCount(2)
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('task_recurrences')->where('task_id', $task['id'])->value('dedupe_key')))->toBe("recur:{$task['id']}:2026-11-25");
    });

    it('starts again in the first open section when it was completed in the done column, and keeps a timed due date\'s time', function () {
        $done = collect($this->sections)->firstWhere('is_done_column', true);
        $task = repeating($this, [], 'FREQ=DAILY');
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['due_at' => '2026-11-25T16:00:00Z'], Api::ifMatch($task['version']))->assertOk();
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/move"), ['project_id' => $this->project['id'], 'section_id' => $done['id']], Api::key())->assertOk(); // completes it

        $next = $this->getJson(Api::url($this->ws, 'tasks/'.tasksTitled($this, 'Weekly report')[1]->id))->json('data');
        expect($next)->toMatchArray(['completed' => false, 'due_at' => '2026-11-26T16:00:00Z', 'due_on' => null])
            ->and($next['projects'][0]['section_id'])->toBe(collect($this->sections)->firstWhere('is_done_column', false)['id']);
    });

    it('counts the next occurrence in the person\'s own day and keeps the local time', function (string $zone, string $rule, string $dueAt, string $next) {
        DB::table('user_profiles')->where('sub', $this->t['owner'])->update(['timezone' => $zone]);
        $task = repeating($this, [], $rule);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['due_at' => $dueAt], Api::ifMatch($task['version']))->assertOk();
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['completed' => true], Api::ifMatch($task['version'] + 1))->assertOk();

        expect($this->getJson(Api::url($this->ws, 'tasks/'.tasksTitled($this, 'Weekly report')[1]->id))->json('data.due_at'))->toBe($next);
    })->with([
        // Friday 19:00 in Mexico City is already Saturday in UTC: the next Friday there, at 19:00 there.
        'Mexico City, weekly on Friday' => ['America/Mexico_City', 'FREQ=WEEKLY;BYDAY=FR', '2026-11-28T01:00:00Z', '2026-12-05T01:00:00Z'],
        // 09:00 in Budapest stays 09:00 after the clocks go forward (UTC+1 → UTC+2 on 28 March 2027).
        'Budapest, daily across the DST change' => ['Europe/Budapest', 'FREQ=DAILY', '2027-03-27T08:00:00Z', '2027-03-28T07:00:00Z'],
        'UTC, monthly on the last Monday' => ['UTC', 'FREQ=MONTHLY;BYDAY=-1MO', '2026-11-30T12:00:00Z', '2026-12-28T12:00:00Z'],
    ]);

    it('accepts only the supported rules, only on a top-level task; null stops the repeat', function () {
        $task = repeating($this);
        $url = Api::url($this->ws, "tasks/{$task['id']}");
        $this->patchJson($url, ['recurrence' => 'FREQ=HOURLY'], Api::ifMatch($task['version']))->assertUnprocessable()->assertJsonPath('errors.recurrence.0', 'errors.recurrence_invalid');
        $sub = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Sub', 'parent_id' => $task['id']], Api::key())->json('data');
        $this->patchJson(Api::url($this->ws, "tasks/{$sub['id']}"), ['recurrence' => 'FREQ=DAILY'], Api::ifMatch(1))->assertUnprocessable();

        $this->patchJson($url, ['recurrence' => null], Api::ifMatch($task['version']))->assertOk()->assertJsonPath('data.recurrence', null);
        $this->patchJson($url, ['completed' => true], Api::ifMatch($task['version'] + 1))->assertOk();
        expect(tasksTitled($this, 'Weekly report'))->toHaveCount(1);
    });

    it('lets the assignee who may only complete trigger the next instance; a private task stays its creator\'s', function () {
        $this->actingAs(Api::user($this->t['member']));
        $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Water the plants', 'assignee_sub' => $this->t['member2'], 'due_on' => '2026-11-25'], Api::key())->assertCreated()->json('data');
        $this->patchJson(Api::url($this->ws, "tasks/{$private['id']}"), ['recurrence' => 'FREQ=DAILY'], Api::ifMatch($private['version']))->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, "tasks/{$private['id']}"), ['completed' => true], Api::ifMatch($private['version'] + 1))->assertOk();

        $next = tasksTitled($this, 'Water the plants')[1];
        expect($next->created_by)->toBe($this->t['member'])->and($next->assignee_sub)->toBe($this->t['member2'])->and(substr((string) $next->due_on, 0, 10))->toBe('2026-11-26');
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, "tasks/{$next->id}"))->assertOk();
        app(DrainOutbox::class)->handle(200);
    });
});

describe('waits on — M3.5', function () {
    beforeEach(function () {
        $make = fn (string $title) => $this->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'project_id' => $this->project['id'], 'section_id' => $this->sections[0]['id']], Api::key())->json('data');
        [$this->a, $this->b, $this->c] = [$make('A'), $make('B'), $make('C')];
        $this->deps = fn (array $task) => Api::url($this->ws, "tasks/{$task['id']}/dependencies");
    });

    it('keeps a blocker the editor cannot see: it was never theirs to drop', function () {
        $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Private of the owner'], Api::key())->assertCreated()->json('data');
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => [$private['id'], $this->b['id']]])->assertOk();

        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => [$this->c['id']]])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'C');
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => [$private['id']]])->assertUnprocessable(); // nor theirs to name

        $this->actingAs(Api::user($this->t['owner']));
        expect(collect($this->getJson(($this->deps)($this->a))->json('data'))->pluck('title')->sort()->values()->all())->toBe(['C', 'Private of the owner']);
    });

    it('marks a task blocked while what it waits on is unfinished', function () {
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => [$this->b['id']]])->assertOk()->assertJsonPath('data.0.title', 'B');
        $board = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))->keyBy('id');
        expect($board[$this->a['id']]['blocked'])->toBeTrue()->and($board[$this->b['id']]['blocked'])->toBeFalse();

        $this->patchJson(Api::url($this->ws, "tasks/{$this->b['id']}"), ['completed' => true], Api::ifMatch(1))->assertOk();
        $this->getJson(Api::url($this->ws, "tasks/{$this->a['id']}"))->assertJsonPath('data.blocked', false);
        $this->getJson(($this->deps)($this->a))->assertOk()->assertJsonPath('data.0.completed', true);
    });

    it('refuses itself and any circle, however long', function () {
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => [$this->a['id']]])->assertUnprocessable();
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => [$this->b['id']]])->assertOk();
        $this->putJson(($this->deps)($this->b), ['blocker_ids' => [$this->c['id']]])->assertOk();
        $this->putJson(($this->deps)($this->c), ['blocker_ids' => [$this->a['id']]])->assertUnprocessable()->assertJsonPath('errors.blocker_ids.0', 'errors.dependency_circle');
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => []])->assertOk()->assertJsonPath('data', []);
    });

    it('needs edit rights, takes only blockers one can see, and never shows a hidden blocker', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data');
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => [$hidden['id'], $this->b['id']]])->assertOk();

        $this->actingAs(Api::user($this->t['member']));
        expect(collect($this->getJson(($this->deps)($this->a))->assertOk()->json('data'))->pluck('title')->all())->toBe(['B']);
        $this->putJson(($this->deps)($this->c), ['blocker_ids' => [$hidden['id']]])->assertUnprocessable();
        $this->putJson(($this->deps)($hidden), ['blocker_ids' => []])->assertNotFound();
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'commenter');
        $this->actingAs(Api::user($this->t['guest']));
        $this->putJson(($this->deps)($this->a), ['blocker_ids' => []])->assertForbidden();
    });
});
