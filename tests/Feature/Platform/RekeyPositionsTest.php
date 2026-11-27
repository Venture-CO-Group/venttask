<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\RekeyLongLists;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M3.8 (ADR-0004): position keys that grew too long are renumbered — the same order, short keys,
 * only the lists that need it — and moving things afterwards still works.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Long', 'template' => 'kanban'], Api::key())->assertCreated()->json('data');
    $this->sections = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections');
    $this->ids = [];
    foreach (['A', 'B', 'C', 'D'] as $title) {
        $this->ids[$title] = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'project_id' => $this->project['id'], 'section_id' => $this->sections[0]['id']], Api::key())->json('data.id');
    }
    $this->order = fn () => collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))
        ->where('section_id', $this->sections[0]['id'])->whereIn('title', ['A', 'B', 'C', 'D'])->sortBy('position', SORT_STRING)->pluck('title')->values()->all();
    $this->rekey = fn (array $list) => Api::inScope($this->ws, $this->t['owner'], fn () => app(RekeyLongLists::class)->handle(DB::connection(), $list, 200, false));
    $this->lists = collect(config('venttask.position_lists'));
});

it('renumbers a list whose keys grew past the threshold, keeping its order — and only that list', function () {
    // Keys as repeated insertion at one spot leaves them: long, and in the order C, A, D, B.
    $long = fn (string $tail) => 'a0'.str_repeat('V', 220).$tail;
    Api::inScope($this->ws, $this->t['owner'], function () use ($long) {
        foreach (['C' => '1', 'A' => '2', 'D' => '3', 'B' => '4'] as $title => $tail) {
            DB::table('project_tasks')->where('task_id', $this->ids[$title])->update(['position' => $long($tail)]);
        }
    });
    $otherSection = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('sections')->where('project_id', $this->project['id'])->pluck('position', 'id')->all());
    expect(($this->order)())->toBe(['C', 'A', 'D', 'B']);

    $done = ($this->rekey)($this->lists->firstWhere('table', 'project_tasks'));

    expect($done)->toHaveCount(1)->and($done[0])->toMatchArray(['project_id' => $this->project['id'], 'section_id' => $this->sections[0]['id']])
        ->and(($this->order)())->toBe(['C', 'A', 'D', 'B'])
        ->and(Api::inScope($this->ws, $this->t['owner'], fn () => (int) DB::table('project_tasks')->where('project_id', $this->project['id'])->max(DB::raw('length(position)'))))->toBeLessThan(10)
        ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('sections')->where('project_id', $this->project['id'])->pluck('position', 'id')->all()))->toBe($otherSection)
        ->and(($this->rekey)($this->lists->firstWhere('table', 'project_tasks')))->toBe([]); // nothing left to do

    // Moving still works on the renumbered list: B between C and A.
    $this->postJson(Api::url($this->ws, "tasks/{$this->ids['B']}/move"), ['project_id' => $this->project['id'], 'section_id' => $this->sections[0]['id'], 'after_id' => $this->ids['C']], Api::key())->assertOk();
    expect(($this->order)())->toBe(['C', 'B', 'A', 'D']);
});

it('leaves lists with short keys alone, and renumbers subtasks and sections the same way', function () {
    expect(($this->rekey)($this->lists->firstWhere('table', 'project_tasks')))->toBe([]);

    $subs = [];
    foreach (['S1', 'S2', 'S3'] as $title) {
        $subs[$title] = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'parent_id' => $this->ids['A']], Api::key())->json('data.id');
    }
    Api::inScope($this->ws, $this->t['owner'], function () use ($subs) {
        foreach (['S3' => 'a', 'S1' => 'b', 'S2' => 'c'] as $title => $tail) {
            DB::table('tasks')->where('id', $subs[$title])->update(['position' => 'a0'.str_repeat('z', 230).$tail]);
        }
        DB::table('sections')->where('id', $this->sections[0]['id'])->update(['position' => 'a0'.str_repeat('V', 240)]);
    });
    $before = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->sortBy('position', SORT_STRING)->pluck('id')->values()->all();

    expect(($this->rekey)($this->lists->first(fn (array $l) => $l['table'] === 'tasks' && ($l['where'] ?? '') === 'parent_id is not null')))->toHaveCount(1)
        ->and(collect($this->getJson(Api::url($this->ws, "tasks/{$this->ids['A']}/subtasks"))->json('data'))->pluck('title')->all())->toBe(['S3', 'S1', 'S2'])
        ->and(($this->rekey)($this->lists->firstWhere('table', 'sections')))->toHaveCount(1)
        ->and(collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->sortBy('position', SORT_STRING)->pluck('id')->values()->all())->toBe($before);
});

it('refuses a list definition it does not know how to read', function () {
    app(RekeyLongLists::class)->handle(DB::connection(), ['table' => 'tasks; drop table tasks', 'partition' => ['parent_id']], 200, false);
})->throws(InvalidArgumentException::class);
