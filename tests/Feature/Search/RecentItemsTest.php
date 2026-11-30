<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.1 U2 (spec 23.1, Figma 137:18054 + dev note): "Recently opened" — the last tasks and projects
 * I opened in this workspace, per person, newest first, 10 at most. A deleted or no-longer-visible
 * item is dropped, never shown (404 rule); recording one I may not see is a 404.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'icon' => '🚀'], Api::key())->json('data');
    $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Review hero copy', 'project_id' => $this->project['id']], Api::key())->json('data');
});

function recent(object $test, string $sub, int $limit = 10): array
{
    $test->actingAs(Api::user($sub));

    return $test->getJson(Api::url($test->ws, "recent?limit={$limit}"))->assertOk()->json('data');
}

it('lists what I opened, newest first, with what the palette shows', function () {
    $this->travelTo(now()->subMinutes(5));
    $this->putJson(Api::url($this->ws, "recent/projects/{$this->project['id']}"))->assertNoContent();
    $this->travelBack();
    $this->putJson(Api::url($this->ws, "recent/tasks/{$this->task['id']}"))->assertNoContent();

    $items = recent($this, $this->t['owner']);
    expect($items)->toHaveCount(2)
        ->and($items[0])->toMatchArray(['type' => 'task', 'id' => $this->task['id'], 'title' => 'Review hero copy', 'completed' => false])
        ->and($items[0]['project'])->toMatchArray(['id' => $this->project['id'], 'name' => 'Website relaunch'])
        ->and($items[1])->toMatchArray(['type' => 'project', 'id' => $this->project['id'], 'title' => 'Website relaunch', 'icon' => '🚀'])
        ->and($items[1]['opened_at'])->toBeString();

    // Opening again moves it to the top (one row per item).
    $this->travel(1)->seconds();
    $this->putJson(Api::url($this->ws, "recent/projects/{$this->project['id']}"))->assertNoContent();
    expect(array_column(recent($this, $this->t['owner']), 'type'))->toBe(['project', 'task']);
});

it('keeps each person\'s list to themselves and to this workspace', function () {
    $this->putJson(Api::url($this->ws, "recent/tasks/{$this->task['id']}"))->assertNoContent();
    expect(recent($this, $this->t['admin']))->toBe([]);

    $other = Api::team('Bravo');
    $this->actingAs(Api::user($other['owner']));
    $this->getJson(Api::url($other['ws'], 'recent'))->assertOk()->assertJsonPath('data', []);
    // Another workspace's task through this one: not found.
    $this->putJson(Api::url($other['ws'], "recent/tasks/{$this->task['id']}"))->assertNotFound();
});

it('refuses to record what I may not see (404, rule 2)', function () {
    $this->actingAs(Api::user($this->t['member2']));
    $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $privateTask = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden'], Api::key())->json('data');

    $this->actingAs(Api::user($this->t['member']));
    $this->putJson(Api::url($this->ws, "recent/projects/{$private['id']}"))->assertNotFound();
    $this->putJson(Api::url($this->ws, "recent/tasks/{$privateTask['id']}"))->assertNotFound();
    $this->putJson(Api::url($this->ws, 'recent/tasks/01JAAAAAAAAAAAAAAAAAAAAAAA'))->assertNotFound();
});

it('drops deleted and no-longer-visible items instead of greying them out', function () {
    $this->actingAs(Api::user($this->t['member']));
    $this->putJson(Api::url($this->ws, "recent/projects/{$this->project['id']}"))->assertNoContent();
    $this->putJson(Api::url($this->ws, "recent/tasks/{$this->task['id']}"))->assertNoContent();
    expect(recent($this, $this->t['member']))->toHaveCount(2);

    // The task goes to the trash; the project becomes private (the member was never added).
    $this->actingAs(Api::user($this->t['owner']));
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertOk();
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch($this->project['version']))->assertOk();

    $items = recent($this, $this->t['member']);
    expect($items)->toBe([])
        ->and(json_encode($items))->not->toContain('Website relaunch');
});

it('never names a private project on a task I still see', function () {
    // The task sits in a workspace project I see and in a private one I do not.
    $this->actingAs(Api::user($this->t['member2']));
    $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_tasks')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $private['id'], 'task_id' => $this->task['id'],
        'position' => 'a0', 'created_at' => now(),
    ]));
    $this->actingAs(Api::user($this->t['member']));
    $this->putJson(Api::url($this->ws, "recent/tasks/{$this->task['id']}"))->assertNoContent();
    expect(json_encode(recent($this, $this->t['member'])))->not->toContain('Secret');
});

it('shows ten at most, newest first, and keeps the table small', function () {
    $this->actingAs(Api::user($this->t['owner']));
    $ids = [];
    for ($i = 0; $i < 25; $i++) {
        $ids[] = $id = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => "Task {$i}"], Api::key())->json('data.id');
        $this->travel(1)->seconds();
        $this->putJson(Api::url($this->ws, "recent/tasks/{$id}"))->assertNoContent();
    }

    $items = recent($this, $this->t['owner']);
    expect($items)->toHaveCount(10)
        ->and($items[0]['id'])->toBe($ids[24])
        ->and(array_column(recent($this, $this->t['owner'], 5), 'id'))->toBe(array_reverse(array_slice($ids, 20)))
        ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('recent_items')->where('sub', $this->t['owner'])->count()))->toBeLessThanOrEqual(20);
    $this->getJson(Api::url($this->ws, 'recent?limit=11'))->assertUnprocessable();
});
