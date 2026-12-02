<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.2 (a), Figma 167:26654 dev note 5: an opened project doc shows in ⌘K Recent ("Doc · project ·
 * when") and in My Day's Jump back in. A doc that became invisible (private project, trash) drops
 * out of both; another workspace's doc never shows; recording one I may not see is a 404 (rule 2).
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'], Api::key())->assertCreated()->json('data');
    $this->doc = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Launch brief'], Api::key())->assertCreated()->json('data');
});

function drRecent(object $test, string $sub): array
{
    $test->actingAs(Api::user($sub));

    return $test->getJson(Api::url($test->ws, 'recent'))->assertOk()->json('data');
}

it('records an opened doc and lists it with its project, newest first', function () {
    $this->actingAs(Api::user($this->t['member']));
    $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Translate landing', 'project_id' => $this->project['id']], Api::key())->json('data');
    $this->travelTo(now()->subMinutes(3));
    $this->putJson(Api::url($this->ws, "recent/tasks/{$task['id']}"))->assertNoContent();
    $this->travelBack();
    $this->putJson(Api::url($this->ws, "recent/docs/{$this->doc['id']}"))->assertNoContent();

    $items = drRecent($this, $this->t['member']);
    expect($items)->toHaveCount(2)
        ->and($items[0])->toMatchArray(['type' => 'doc', 'id' => $this->doc['id'], 'title' => 'Launch brief'])
        ->and($items[0]['project'])->toMatchArray(['id' => $this->project['id'], 'name' => 'Website relaunch'])
        ->and($items[0]['opened_at'])->toBeString()
        ->and($items[1]['type'])->toBe('task');
});

it('drops a doc that went to the trash, comes back with it, and drops it when the project turns private', function () {
    $this->actingAs(Api::user($this->t['member']));
    $this->putJson(Api::url($this->ws, "recent/docs/{$this->doc['id']}"))->assertNoContent();
    expect(drRecent($this, $this->t['member']))->toHaveCount(1);

    $this->actingAs(Api::user($this->t['owner']));
    $this->deleteJson(Api::url($this->ws, "docs/{$this->doc['id']}"))->assertOk();
    expect(drRecent($this, $this->t['member']))->toBe([]);

    $this->actingAs(Api::user($this->t['owner']));
    $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/restore"))->assertOk();
    expect(drRecent($this, $this->t['member']))->toHaveCount(1);

    $this->actingAs(Api::user($this->t['owner']));
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch($this->project['version']))->assertOk();
    expect(drRecent($this, $this->t['member']))->toBe([]);
});

it('refuses to record a doc I may not see, a trashed one, or one of another workspace (404)', function () {
    $this->actingAs(Api::user($this->t['member2']));
    $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $hidden = $this->postJson(Api::url($this->ws, "projects/{$private['id']}/docs"), ['title' => 'Hidden'], Api::key())->assertCreated()->json('data');

    $this->actingAs(Api::user($this->t['member']));
    $this->putJson(Api::url($this->ws, "recent/docs/{$hidden['id']}"))->assertNotFound();
    $this->putJson(Api::url($this->ws, 'recent/docs/01JAAAAAAAAAAAAAAAAAAAAAAA'))->assertNotFound();

    $this->actingAs(Api::user($this->t['owner']));
    $this->deleteJson(Api::url($this->ws, "docs/{$this->doc['id']}"))->assertOk();
    $this->putJson(Api::url($this->ws, "recent/docs/{$this->doc['id']}"))->assertNotFound();

    $other = Api::team('Bravo');
    $this->actingAs(Api::user($other['owner']));
    $this->putJson(Api::url($other['ws'], "recent/docs/{$hidden['id']}"))->assertNotFound();
    $this->getJson(Api::url($other['ws'], 'recent'))->assertOk()->assertJsonPath('data', []);
});

it('keeps the item_type column closed: only task, project and doc', function () {
    $insert = fn (string $type) => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('recent_items')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'sub' => 'probe', 'item_type' => $type,
        'item_id' => $this->doc['id'], 'opened_at' => now(),
    ]));
    $insert('doc');
    expect(fn () => $insert('form'))->toThrow(QueryException::class);
});
