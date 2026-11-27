<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M3.7 (spec 8.5, Figma 116:5931): the trash — what was deleted, by whom, until when; restore; or
 * delete for good: one item by whoever may, everything by workspace owners and admins. Only rows
 * that are in the trash are ever removed.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-26 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'commenter');
    $make = fn (string $title, ?string $parent = null) => $this->postJson(Api::url($this->ws, 'tasks'), array_filter(['title' => $title, 'project_id' => $parent === null ? $this->project['id'] : null, 'parent_id' => $parent]), Api::key())->assertCreated()->json('data');
    $this->task = $make('Old sitemap');
    $this->sub = $make('Its subtask', $this->task['id']);
    $this->live = $make('Still alive');
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertOk();
});

function exists(object $test, string $table, string $id): bool
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table($table)->where('id', $id)->exists());
}

it('lists what is in the trash: from where, by whom, until when — one row per deletion', function () {
    $trash = $this->getJson(Api::url($this->ws, 'trash'))->assertOk()->json();
    expect($trash['tasks'])->toHaveCount(1)
        ->and($trash['tasks'][0])->toMatchArray(['id' => $this->task['id'], 'from' => 'Launch', 'deleted_by' => $this->t['owner'], 'deleted_by_name' => 'Test '.$this->t['owner']])
        ->and(strtotime($trash['tasks'][0]['expires_at']) - strtotime($trash['tasks'][0]['deleted_at']))->toBe(30 * 86400) // the database's clock stamps the deletion
        ->and($trash['retention_days'])->toBe(30)->and($trash['can_empty'])->toBeTrue();
    $this->actingAs(Api::user($this->t['member']));
    expect($this->getJson(Api::url($this->ws, 'trash'))->json('can_empty'))->toBeFalse();
});

it('deletes one task for good with its subtasks — editors may, commenters may not; a live task never', function () {
    $this->actingAs(Api::user($this->t['member2']));
    $this->deleteJson(Api::url($this->ws, "trash/tasks/{$this->task['id']}"))->assertForbidden();
    $this->actingAs(Api::user($this->t['member']));
    $this->deleteJson(Api::url($this->ws, "trash/tasks/{$this->live['id']}"))->assertNotFound();
    expect(exists($this, 'tasks', $this->live['id']))->toBeTrue();

    $this->deleteJson(Api::url($this->ws, "trash/tasks/{$this->task['id']}"))->assertOk();
    expect(exists($this, 'tasks', $this->task['id']))->toBeFalse()->and(exists($this, 'tasks', $this->sub['id']))->toBeFalse()
        ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'trash.purged')->where('actor_sub', $this->t['member'])->count()))->toBe(1);
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/restore"), [], Api::key())->assertNotFound();
});

it('deletes a trashed project for good with the tasks that lived only in it; only its admins may', function () {
    $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'], Api::key())->json('data');
    $shared = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'In both', 'project_id' => $this->project['id']], Api::key())->json('data');
    $this->postJson(Api::url($this->ws, "tasks/{$shared['id']}/projects"), ['project_id' => $other['id']], Api::key())->assertSuccessful();
    $this->deleteJson(Api::url($this->ws, "trash/projects/{$this->project['id']}"))->assertNotFound(); // not in the trash
    $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();

    $this->actingAs(Api::user($this->t['member']));
    $this->deleteJson(Api::url($this->ws, "trash/projects/{$this->project['id']}"))->assertNotFound(); // an editor does not manage it
    $this->actingAs(Api::user($this->t['owner']));
    $this->deleteJson(Api::url($this->ws, "trash/projects/{$this->project['id']}"))->assertOk();

    expect(exists($this, 'projects', $this->project['id']))->toBeFalse()->and(exists($this, 'tasks', $this->live['id']))->toBeFalse()
        ->and(exists($this, 'tasks', $shared['id']))->toBeTrue()->and(exists($this, 'projects', $other['id']))->toBeTrue();
});

it('empties the trash for owners and admins only — never another person\'s private task, never anything live', function () {
    $this->actingAs(Api::user($this->t['member']));
    $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'My private note'], Api::key())->json('data');
    $this->deleteJson(Api::url($this->ws, "tasks/{$private['id']}"))->assertOk();
    $this->deleteJson(Api::url($this->ws, 'trash'))->assertForbidden();

    $this->actingAs(Api::user($this->t['admin']));
    $this->deleteJson(Api::url($this->ws, 'trash'))->assertOk()->assertJsonPath('data.tasks', 2);
    expect(exists($this, 'tasks', $this->task['id']))->toBeFalse()->and(exists($this, 'tasks', $this->live['id']))->toBeTrue()
        ->and(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('tasks')->where('id', $private['id'])->whereNotNull('deleted_at')->exists(), 'member'))->toBeTrue()
        ->and($this->getJson(Api::url($this->ws, 'trash'))->json('tasks'))->toBe([]);
});
