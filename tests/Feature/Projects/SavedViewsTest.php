<?php

declare(strict_types=1);

use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Projects\Http\Requests\SavedViewRequest;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.3 (Figma 167:26610 + Dev notes 1–5): saved views per project. A personal view is its owner's
 * only; a shared one every project viewer reads, its editors and up write. The config is a closed
 * shape (filter, sort, group, swimlanes, card fields, columns, zoom); an update needs If-Match (409
 * with the current view); deleting is undoable; a foreign or deleted view is 404.
 */

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Views', 'template' => 'kanban'], Api::key())->assertCreated()->json('data.id');
});

function svConfig(array $extra = []): array
{
    return [
        'filter' => ['mine' => true, 'assignees' => ['sub-a'], 'status' => 'open'],
        'sort' => ['field' => 'due', 'dir' => 'asc'],
        'group' => 'priority',
        ...$extra,
    ];
}

function svCreate(object $test, string $name = 'My overdue', bool $shared = false, string $type = 'list', ?array $config = null)
{
    return $test->postJson(Api::url($test->ws, "projects/{$test->project}/saved-views"), ['name' => $name, 'view_type' => $type, 'config' => $config ?? svConfig(), 'shared' => $shared], Api::key());
}

it('saves a personal view and gives back exactly what was saved', function () {
    $config = svConfig(['lanes' => ['by' => 'field', 'field' => (string) Str::ulid()], 'card' => ['cover' => false, 'fields' => []]]);
    $view = svCreate($this, '  Overdue · design  ', type: 'board', config: $config)->assertCreated()->json('data');

    expect($view)->toMatchArray(['name' => 'Overdue · design', 'view_type' => 'board', 'shared' => false, 'mine' => true, 'can_edit' => true, 'version' => 1, 'project_id' => $this->project])
        ->and($view['config'])->toEqual($config);
    expect($this->getJson(Api::url($this->ws, "saved-views/{$view['id']}"))->assertOk()->assertHeader('ETag', '"1"')->json('data.config'))->toEqual($config);
    $list = $this->getJson(Api::url($this->ws, "projects/{$this->project}/saved-views"))->assertOk();
    expect($list->json('data.*.id'))->toBe([$view['id']])
        ->and($list->json('meta'))->toBe(['can_save_personal' => true, 'can_save_shared' => true]);
});

it('shows a personal view to its owner only and a shared one to every project viewer', function () {
    $personal = svCreate($this, 'Mine')->json('data.id');
    $shared = svCreate($this, 'Sprint board', shared: true)->json('data.id');

    $this->actingAs(Api::user($this->t['member2']));
    $list = $this->getJson(Api::url($this->ws, "projects/{$this->project}/saved-views"))->assertOk();
    expect($list->json('data.*.id'))->toBe([$shared])
        ->and($list->json('data.0'))->toMatchArray(['mine' => false, 'shared' => true]);
    $this->getJson(Api::url($this->ws, "saved-views/{$personal}"))->assertNotFound();
    $this->patchJson(Api::url($this->ws, "saved-views/{$personal}"), ['name' => 'Taken'], Api::ifMatch(1))->assertNotFound();
    $this->deleteJson(Api::url($this->ws, "saved-views/{$personal}"))->assertNotFound();
    $this->getJson(Api::url($this->ws, "saved-views/{$shared}"))->assertOk();
});

it('lists personal views first, then shared ones, each in their saved order', function () {
    $a = svCreate($this, 'A')->json('data.id');
    $s1 = svCreate($this, 'S1', shared: true)->json('data.id');
    $b = svCreate($this, 'B')->json('data.id');
    $s2 = svCreate($this, 'S2', shared: true)->json('data.id');

    expect($this->getJson(Api::url($this->ws, "projects/{$this->project}/saved-views"))->json('data.*.id'))->toBe([$a, $b, $s1, $s2]);

    // Reorder (fractional position): B before A, S1 after S2.
    $this->patchJson(Api::url($this->ws, "saved-views/{$b}"), ['before_id' => $a], Api::ifMatch(1))->assertOk();
    $this->patchJson(Api::url($this->ws, "saved-views/{$s1}"), ['after_id' => $s2], Api::ifMatch(1))->assertOk();
    expect($this->getJson(Api::url($this->ws, "projects/{$this->project}/saved-views"))->json('data.*.id'))->toBe([$b, $a, $s2, $s1]);

    // A neighbour from the other group (or another project) is not a place.
    $this->patchJson(Api::url($this->ws, "saved-views/{$a}"), ['after_id' => $s1], Api::ifMatch(1))->assertNotFound();
});

it('validates the name (1–60), the type and the closed config shape', function (array $body, string $field) {
    $base = ['name' => 'Ok', 'view_type' => 'list', 'config' => svConfig(), 'shared' => false];
    $this->postJson(Api::url($this->ws, "projects/{$this->project}/saved-views"), array_replace($base, $body), Api::key())
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'empty name' => [['name' => '   '], 'name'],
    'long name' => [['name' => str_repeat('a', 61)], 'name'],
    'unknown type' => [['view_type' => 'gantt'], 'view_type'],
    'unknown config key' => [['config' => ['secret' => 1]], 'config'],
    'bad sort' => [['config' => ['sort' => ['field' => 'drop table', 'dir' => 'asc']]], 'config.sort.field'],
    'too many assignees' => [['config' => ['filter' => ['assignees' => array_fill(0, 21, 'x')]]], 'config.filter.assignees'],
    // Columns come with the table (M7.4); the timeline's zoom and grouping only on a timeline view (M7.5).
    'zoom on a list view' => [['config' => ['zoom' => 'week']], 'config.zoom'],
    'timeline grouping on a list view' => [['config' => ['timeline_group' => 'assignee']], 'config.timeline_group'],
    'unknown zoom' => [['view_type' => 'timeline', 'config' => ['zoom' => 'quarter']], 'config.zoom'],
    'columns before the table' => [['config' => ['columns' => ['title']]], 'config.columns'],
    // Security review: a keyed object in place of a list, and a config over the size limit.
    'keyed assignees' => [['config' => ['filter' => ['assignees' => ['k' => 'sub-a']]]], 'config.filter.assignees'],
    'keyed columns' => [['config' => ['columns' => ['evil' => 'title']]], 'config.columns'],
    'keyed card fields' => [['config' => ['card' => ['fields' => ['foo' => '01J0000000000000000000000A']]]], 'config.card.fields'],
]);

it('M7.5: keeps a timeline view with its zoom and grouping; a list view cannot take them in an update', function () {
    $made = $this->postJson(Api::url($this->ws, "projects/{$this->project}/saved-views"), ['name' => 'Plan', 'view_type' => 'timeline', 'config' => ['zoom' => 'month', 'timeline_group' => 'assignee'], 'shared' => false], Api::key())
        ->assertCreated()->assertJsonPath('data.view_type', 'timeline')->assertJsonPath('data.config.zoom', 'month')->assertJsonPath('data.config.timeline_group', 'assignee')->json('data');
    $this->patchJson(Api::url($this->ws, "saved-views/{$made['id']}"), ['config' => ['zoom' => 'day']], Api::ifMatch($made['version']))->assertOk()->assertJsonPath('data.config.zoom', 'day');

    $list = svCreate($this, 'Flat')->json('data');
    $this->patchJson(Api::url($this->ws, "saved-views/{$list['id']}"), ['config' => ['zoom' => 'day']], Api::ifMatch($list['version']))->assertUnprocessable()->assertJsonValidationErrors('config.zoom');
});

it('fits the largest valid config under the size limit (the limit itself answers 422, never a CHECK 500)', function () {
    $labels = array_map(fn (int $i): string => '01J00000000000000000000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, 10));
    $big = ['filter' => ['labels' => $labels, 'assignees' => array_fill(0, 20, str_repeat('s', 64)), 'fields' => array_combine(
        array_map(fn (int $i): string => '01J00000000000000000000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, 5)),
        array_fill(0, 5, str_repeat('x', 64)),
    )], 'card' => ['fields' => array_slice($labels, 0, 4)]];
    $size = strlen((string) json_encode($big));
    expect($size)->toBeLessThan(SavedViewRequest::CONFIG_BYTES);
    svCreate($this, 'Big', config: $big)->assertCreated();
});

it('refuses an Undo that would go over the limit', function () {
    $id = svCreate($this, 'Kept')->json('data.id');
    $token = $this->deleteJson(Api::url($this->ws, "saved-views/{$id}"))->assertOk()->json('undo_token');
    Api::inScope($this->ws, $this->t['member'], function (): void {
        $rows = [];
        foreach (range(1, 50) as $i) {
            $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $this->project, 'owner_sub' => $this->t['member'], 'name' => "V{$i}", 'view_type' => 'list', 'config' => '{}', 'shared' => false, 'position' => 'b'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'version' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('saved_views')->insert($rows);
    }, 'member');

    expect($this->postJson("/api/v1/undo/{$token}")->status())->toBe(422);
    $this->getJson(Api::url($this->ws, "saved-views/{$id}"))->assertNotFound();
});

it('an Undo redeemed after the owner lost the right to write it is refused, and the token stays usable', function () {
    $this->actingAs(Api::user($this->t['owner']));
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Undo later', 'visibility' => 'private'], Api::key())->json('data.id');
    Api::addToProject($this->ws, $this->t['owner'], $project, $this->t['member2'], 'commenter');
    $this->actingAs(Api::user($this->t['member2']));
    $view = $this->postJson(Api::url($this->ws, "projects/{$project}/saved-views"), ['name' => 'Mine', 'view_type' => 'list', 'config' => [], 'shared' => false], Api::key())->json('data.id');
    $token = $this->deleteJson(Api::url($this->ws, "saved-views/{$view}"))->assertOk()->json('undo_token');
    $role = fn (string $to) => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $project)->where('sub', $this->t['member2'])->update(['role' => $to]));

    $role('viewer');
    $this->postJson("/api/v1/undo/{$token}")->assertForbidden();
    $this->getJson(Api::url($this->ws, "saved-views/{$view}"))->assertNotFound();
    $role('commenter');
    $this->postJson("/api/v1/undo/{$token}")->assertSuccessful();
    $this->getJson(Api::url($this->ws, "saved-views/{$view}"))->assertOk();
});

it('makes every view read-only in an archived project, the owner\'s personal ones too', function () {
    $mine = svCreate($this, 'Mine')->json('data.id');
    $shared = svCreate($this, 'Ours', shared: true)->json('data.id');
    Api::inScope($this->ws, $this->t['member'], fn () => DB::table('projects')->where('id', $this->project)->update(['archived_at' => now()]), 'member');

    foreach ([$mine, $shared] as $id) {
        $this->getJson(Api::url($this->ws, "saved-views/{$id}"))->assertOk()->assertJsonPath('data.can_edit', false);
        $this->patchJson(Api::url($this->ws, "saved-views/{$id}"), ['name' => 'Renamed'], Api::ifMatch(1))->assertForbidden();
        $this->deleteJson(Api::url($this->ws, "saved-views/{$id}"))->assertForbidden();
    }
    expect($this->getJson(Api::url($this->ws, "projects/{$this->project}/saved-views"))->json('meta'))->toBe(['can_save_personal' => false, 'can_save_shared' => false]);
});

it('keeps a personal view read-only for its owner once they can no longer comment', function () {
    $this->actingAs(Api::user($this->t['owner']));
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Downgraded', 'visibility' => 'private'], Api::key())->json('data.id');
    Api::addToProject($this->ws, $this->t['owner'], $project, $this->t['member2'], 'commenter');
    $this->actingAs(Api::user($this->t['member2']));
    $view = $this->postJson(Api::url($this->ws, "projects/{$project}/saved-views"), ['name' => 'Mine', 'view_type' => 'list', 'config' => [], 'shared' => false], Api::key())->assertCreated()->json('data.id');
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $project)->where('sub', $this->t['member2'])->update(['role' => 'viewer']));

    $this->getJson(Api::url($this->ws, "saved-views/{$view}"))->assertOk()->assertJsonPath('data.can_edit', false);
    // 403 before If-Match is even read (a read-only view says so first).
    $this->patchJson(Api::url($this->ws, "saved-views/{$view}"), ['name' => 'Renamed'])->assertForbidden();
    $this->deleteJson(Api::url($this->ws, "saved-views/{$view}"))->assertForbidden();
});

it('accepts a 60-character name and counts characters, not bytes', function () {
    svCreate($this, str_repeat('é', 60))->assertCreated();
});

it('requires If-Match on an update and answers 409 with the current view on a stale one', function () {
    $id = svCreate($this, 'Sprint board', shared: true)->json('data.id');

    $this->patchJson(Api::url($this->ws, "saved-views/{$id}"), ['name' => 'No version'])->assertStatus(428);
    $this->patchJson(Api::url($this->ws, "saved-views/{$id}"), ['config' => svConfig(['group' => 'due'])], Api::ifMatch(1))
        ->assertOk()->assertHeader('ETag', '"2"')->assertJsonPath('data.version', 2)->assertJsonPath('data.config.group', 'due');

    $stale = $this->patchJson(Api::url($this->ws, "saved-views/{$id}"), ['name' => 'Late'], Api::ifMatch(1))->assertStatus(409);
    expect($stale->json('code'))->toBe('version_conflict')
        ->and($stale->json('current.version'))->toBe(2)
        ->and($stale->json('current.config.group'))->toBe('due')
        ->and($stale->json('current.name'))->toBe('Sprint board');
});

it('lets editors and up write shared views; a commenter saves personal ones only; a viewer saves nothing', function () {
    foreach (['editor' => [true, true], 'commenter' => [true, false], 'viewer' => [false, false]] as $role => [$personal, $sharing]) {
        $this->actingAs(Api::user($this->t['owner']));
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => "P {$role}", 'visibility' => 'private'], Api::key())->json('data.id');
        $view = $this->postJson(Api::url($this->ws, "projects/{$private}/saved-views"), ['name' => 'Team', 'view_type' => 'board', 'config' => [], 'shared' => true], Api::key())->assertCreated()->json('data.id');
        Api::addToProject($this->ws, $this->t['owner'], $private, $this->t['member2'], $role);

        $this->actingAs(Api::user($this->t['member2']));
        $meta = $this->getJson(Api::url($this->ws, "projects/{$private}/saved-views"))->assertOk()->json('meta');
        expect($meta)->toBe(['can_save_personal' => $personal, 'can_save_shared' => $sharing], $role);
        expect($this->postJson(Api::url($this->ws, "projects/{$private}/saved-views"), ['name' => 'Mine', 'view_type' => 'list', 'config' => [], 'shared' => false], Api::key())->status())->toBe($personal ? 201 : 403, $role);
        expect($this->postJson(Api::url($this->ws, "projects/{$private}/saved-views"), ['name' => 'Ours', 'view_type' => 'list', 'config' => [], 'shared' => true], Api::key())->status())->toBe($sharing ? 201 : 403, $role);
        expect($this->patchJson(Api::url($this->ws, "saved-views/{$view}"), ['name' => 'Renamed'], Api::ifMatch(1))->status())->toBe($sharing ? 200 : 403, $role);
        expect($this->getJson(Api::url($this->ws, "saved-views/{$view}"))->json('data.can_edit'))->toBe($sharing, $role);
    }
});

it('gives a guest the shared views read-only, even as a project editor', function () {
    $this->actingAs(Api::user($this->t['owner']));
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'With a guest', 'visibility' => 'private'], Api::key())->json('data.id');
    $view = $this->postJson(Api::url($this->ws, "projects/{$project}/saved-views"), ['name' => 'Team', 'view_type' => 'list', 'config' => [], 'shared' => true], Api::key())->json('data.id');
    Api::addToProject($this->ws, $this->t['owner'], $project, $this->t['guest'], 'editor');

    $this->actingAs(Api::user($this->t['guest']));
    $list = $this->getJson(Api::url($this->ws, "projects/{$project}/saved-views"))->assertOk();
    expect($list->json('data.*.id'))->toBe([$view])
        ->and($list->json('meta'))->toBe(['can_save_personal' => false, 'can_save_shared' => false])
        ->and($list->json('data.0.can_edit'))->toBeFalse();
    $this->postJson(Api::url($this->ws, "projects/{$project}/saved-views"), ['name' => 'Mine', 'view_type' => 'list', 'config' => [], 'shared' => false], Api::key())->assertForbidden();
    $this->patchJson(Api::url($this->ws, "saved-views/{$view}"), ['name' => 'Mine now'], Api::ifMatch(1))->assertForbidden();
    $this->deleteJson(Api::url($this->ws, "saved-views/{$view}"))->assertForbidden();
});

it('deletes with Undo: gone at once (404), back after the Undo', function () {
    $id = svCreate($this, 'Design review')->json('data.id');
    $token = $this->deleteJson(Api::url($this->ws, "saved-views/{$id}"))->assertOk()->json('undo_token');

    $this->getJson(Api::url($this->ws, "saved-views/{$id}"))->assertNotFound();
    expect($this->getJson(Api::url($this->ws, "projects/{$this->project}/saved-views"))->json('data'))->toBe([]);
    $this->postJson("/api/v1/undo/{$token}")->assertSuccessful();
    $this->getJson(Api::url($this->ws, "saved-views/{$id}"))->assertOk()->assertJsonPath('data.name', 'Design review');
});

it('answers 404 for a view of another workspace, whatever its id says', function () {
    $mine = svCreate($this, 'Mine', shared: true)->json('data.id');
    $other = Api::team('Bravo');
    $this->actingAs(Api::user($other['owner']));
    $theirs = $this->postJson(Api::url($other['ws'], 'projects'), ['name' => 'Theirs'], Api::key())->json('data.id');
    $view = $this->postJson(Api::url($other['ws'], "projects/{$theirs}/saved-views"), ['name' => 'Bravo view', 'view_type' => 'list', 'config' => [], 'shared' => true], Api::key())->assertCreated()->json('data.id');

    $this->actingAs(Api::user($this->t['member']));
    $this->getJson(Api::url($this->ws, "saved-views/{$view}"))->assertNotFound();
    $this->patchJson(Api::url($this->ws, "saved-views/{$view}"), ['name' => 'x'], Api::ifMatch(1))->assertNotFound();
    $this->deleteJson(Api::url($this->ws, "saved-views/{$view}"))->assertNotFound();
    $this->patchJson(Api::url($this->ws, "saved-views/{$mine}"), ['after_id' => $view], Api::ifMatch(1))->assertNotFound();
    $this->getJson(Api::url($other['ws'], "saved-views/{$mine}"))->assertNotFound();
});

it('answers 404 on every saved-view route of a private project to an outsider', function () {
    $this->actingAs(Api::user($this->t['member2']));
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data.id');
    $view = $this->postJson(Api::url($this->ws, "projects/{$secret}/saved-views"), ['name' => 'Shared inside', 'view_type' => 'list', 'config' => [], 'shared' => true], Api::key())->assertCreated()->json('data.id');

    foreach (['member', 'guest'] as $outsider) {
        $this->actingAs(Api::user($this->t[$outsider]));
        $this->getJson(Api::url($this->ws, "projects/{$secret}/saved-views"))->assertNotFound();
        $this->postJson(Api::url($this->ws, "projects/{$secret}/saved-views"), ['name' => ''], Api::key())->assertNotFound();
        $this->getJson(Api::url($this->ws, "saved-views/{$view}"))->assertNotFound();
        $this->patchJson(Api::url($this->ws, "saved-views/{$view}"), ['name' => ''], Api::ifMatch(1))->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "saved-views/{$view}"))->assertNotFound();
    }
});

it('keeps at most 50 personal views per person and 50 shared ones per project', function () {
    Api::inScope($this->ws, $this->t['member'], function (): void {
        $rows = [];
        foreach (range(1, 50) as $i) {
            $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $this->project, 'owner_sub' => $this->t['member'], 'name' => "V{$i}", 'view_type' => 'list', 'config' => '{}', 'shared' => false, 'position' => 'a'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'version' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('saved_views')->insert($rows);
    }, 'member');

    svCreate($this, 'One too many')->assertUnprocessable()->assertJsonPath('code', 'saved_views_limit');
    svCreate($this, 'Shared is its own count', shared: true)->assertCreated();
});

it('enforces the schema: name 1–60, known type, a small object config, a personal view has an owner', function (array $row) {
    $base = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $this->project, 'owner_sub' => $this->t['member'], 'name' => 'Ok', 'view_type' => 'list', 'config' => '{}', 'shared' => false, 'position' => 'a0', 'version' => 1, 'created_at' => now(), 'updated_at' => now()];
    expect(fn () => Api::inScope($this->ws, $this->t['member'], fn () => DB::table('saved_views')->insert(array_replace($base, $row)), 'member'))
        ->toThrow(QueryException::class);
})->with([
    'blank name' => [['name' => '  ']],
    'long name' => [['name' => str_repeat('a', 61)]],
    'unknown type' => [['view_type' => 'gantt']],
    'array config' => [['config' => '[]']],
    'huge config' => [['config' => json_encode(['filter' => ['x' => str_repeat('a', 17000)]])]],
    'personal without owner' => [['owner_sub' => null]],
]);

it('forgets a removed member\'s personal views and keeps their shared ones', function () {
    $personal = svCreate($this, 'Mine')->json('data.id');
    $shared = svCreate($this, 'Ours', shared: true)->json('data.id');

    app(WorkspaceScope::class)->run(WorkspaceContext::scoped($this->t['owner'], $this->ws['id'], 'owner'), fn () => app(ProjectMemberships::class)->forget(app(WorkspaceContext::class), $this->t['member']));

    Api::inScope($this->ws, $this->t['owner'], function () use ($personal, $shared): void {
        expect(DB::table('saved_views')->where('id', $personal)->exists())->toBeFalse()
            ->and(DB::table('saved_views')->where('id', $shared)->exists())->toBeTrue();
    });
});
