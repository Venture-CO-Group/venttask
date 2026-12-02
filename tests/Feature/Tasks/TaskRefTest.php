<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.2 T9 (spec 23.2, Figma 139:20343 + dev notes): a link to a task in a description or a comment
 * is a `taskRef` node (id + workspace). It is resolved per viewer: a task they may not see — private,
 * in a private project, deleted, in another workspace or never there — is one and the same
 * "restricted task", with no title and no hint that it exists (rules 1, 2).
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->json('data');
    $this->todo = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->pluck('id', 'name')->all()['To do'];
});

function refTask(object $test, array $body = [], ?string $as = null): array
{
    if ($as !== null) {
        $test->actingAs(Api::user($test->t[$as]));
    }
    $task = $test->postJson(Api::url($test->ws, 'tasks'), ['title' => 'T', 'project_id' => $test->project['id'], 'section_id' => $test->todo, ...$body], Api::key())->assertCreated()->json('data');
    $test->actingAs(Api::user($test->t['member']));

    return $task;
}

function refDoc(string $workspace, string ...$ids): array
{
    $inline = [['type' => 'text', 'text' => 'See ']];
    foreach ($ids as $id) {
        $inline[] = ['type' => 'taskRef', 'attrs' => ['id' => $id, 'workspace' => $workspace, 'title' => 'leaked?']];
    }

    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $inline]]];
}

function refCards(object $test, array $ids, string $as = 'member'): array
{
    $test->actingAs(Api::user($test->t[$as]));
    $query = http_build_query(['ids' => $ids]);

    return collect($test->getJson(Api::url($test->ws, "task-refs?{$query}"))->assertOk()->json('data'))->keyBy('id')->all();
}

describe('taskRef in descriptions and comments — T9', function () {
    it('stores a task link in a description with its id and workspace only; a link into another workspace is dropped', function () {
        $target = refTask($this, ['title' => 'Build blog template']);
        $source = refTask($this, ['title' => 'Review copy']);
        $other = Api::team('Beta');

        $saved = $this->patchJson(Api::url($this->ws, "tasks/{$source['id']}"), [
            'description' => refDoc($this->ws['id'], $target['id']),
        ], Api::ifMatchDescription(1, 1))->assertOk()->json('data.description');
        expect($saved['content'][0]['content'][1])->toBe(['type' => 'taskRef', 'attrs' => ['id' => $target['id'], 'workspace' => $this->ws['id']]]);

        $foreign = $this->patchJson(Api::url($this->ws, "tasks/{$source['id']}"), ['description' => refDoc($other['ws']['id'], $target['id'])], Api::ifMatchDescription(2, 2))->assertOk()->json('data.description');
        expect(json_encode($foreign))->not->toContain('taskRef');
    });

    it('keeps a task link in a comment', function () {
        $target = refTask($this, ['title' => 'Build blog template']);
        $source = refTask($this);
        $this->postJson(Api::url($this->ws, "tasks/{$source['id']}/comments"), ['body' => refDoc($this->ws['id'], $target['id'])], Api::key())->assertCreated();

        $comment = collect($this->getJson(Api::url($this->ws, "tasks/{$source['id']}/timeline"))->json('items'))->firstWhere('type', 'comment');
        expect($comment['body']['content'][0]['content'][1]['attrs'])->toBe(['id' => $target['id'], 'workspace' => $this->ws['id']]);
    });
});

describe('resolving task links per viewer — rules 1 and 2', function () {
    it('gives a visible task its title, status, type, project and section', function () {
        $task = refTask($this, ['title' => 'Build blog template', 'type' => 'milestone']);

        $card = refCards($this, [$task['id']])[$task['id']];
        expect($card)->toMatchArray([
            'id' => $task['id'], 'restricted' => false, 'title' => 'Build blog template', 'completed' => false,
            'type' => 'milestone', 'project_id' => $this->project['id'], 'project_name' => 'Launch', 'section_name' => 'To do',
        ]);
    });

    it('answers the same "restricted" card for a private, a deleted, a foreign and a made-up task', function () {
        $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine only'], Api::key())->assertCreated()->json('data'); // no project: private
        $privateProject = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
        $inPrivate = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $privateProject['id']], Api::key())->assertCreated()->json('data');
        $deleted = refTask($this, ['title' => 'Gone']);
        $this->deleteJson(Api::url($this->ws, "tasks/{$deleted['id']}"))->assertOk();
        $other = Api::team('Beta');
        $foreign = $this->actingAs(Api::user($other['owner']))->postJson(Api::url($other['ws'], 'tasks'), ['title' => 'Elsewhere'], Api::key())->assertCreated()->json('data');
        $this->actingAs(Api::user($this->t['member']));
        $madeUp = '01JZZZZZZZZZZZZZZZZZZZZZZZ';

        $ids = [$private['id'], $inPrivate['id'], $deleted['id'], $foreign['id'], $madeUp];
        $cards = refCards($this, $ids, 'member2');
        foreach ($ids as $id) {
            expect($cards[$id])->toBe(['id' => $id, 'restricted' => true]);
        }
        // The owner of the workspace is not let into a private task either (ADR-0003).
        expect(refCards($this, [$private['id']], 'owner')[$private['id']])->toBe(['id' => $private['id'], 'restricted' => true])
            ->and(refCards($this, [$private['id']], 'member')[$private['id']]['title'])->toBe('Mine only');
    });

    it('lets a guest see only the tasks of projects they were added to', function () {
        $task = refTask($this, ['title' => 'Team only']);

        expect(refCards($this, [$task['id']], 'guest')[$task['id']])->toBe(['id' => $task['id'], 'restricted' => true]);
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
        expect(refCards($this, [$task['id']], 'guest')[$task['id']]['title'])->toBe('Team only');
    });

    it('refuses a malformed or oversized list', function () {
        $this->getJson(Api::url($this->ws, 'task-refs?ids[]=nope'))->assertStatus(422);
        $this->getJson(Api::url($this->ws, 'task-refs'))->assertStatus(422);
        $many = http_build_query(['ids' => array_fill(0, 51, '01JZZZZZZZZZZZZZZZZZZZZZZZ')]);
        $this->getJson(Api::url($this->ws, "task-refs?{$many}"))->assertStatus(422);
    });

    it('is a 404 for a workspace one is not in', function () {
        $other = Api::team('Beta');
        $this->getJson(Api::url($other['ws'], 'task-refs?ids[]=01JZZZZZZZZZZZZZZZZZZZZZZZ'))->assertNotFound();
    });
});

describe('"Mentioned in …" on the linked task — dev note 2', function () {
    it('adds one line to the linked task, shown only to those who may see the source', function () {
        $target = refTask($this, ['title' => 'Build blog template']);
        $source = refTask($this, ['title' => 'Review copy']);

        $this->patchJson(Api::url($this->ws, "tasks/{$source['id']}"), ['description' => refDoc($this->ws['id'], $target['id'])], Api::ifMatchDescription(1, 1))->assertOk();
        // Saving the same link again tells nothing new.
        $this->patchJson(Api::url($this->ws, "tasks/{$source['id']}"), ['description' => refDoc($this->ws['id'], $target['id'], $target['id'])], Api::ifMatchDescription(2, 2))->assertOk();

        $lines = collect($this->getJson(Api::url($this->ws, "tasks/{$target['id']}/timeline"))->json('items'))->where('kind', 'task_ref')->values();
        expect($lines)->toHaveCount(1)
            ->and($lines[0]['source'])->toBe(['id' => $source['id'], 'title' => 'Review copy', 'kind' => 'task']);

        // A private source (only its creator sees it) is not told to anyone else.
        $secret = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Secret source'], Api::key())->assertCreated()->json('data');
        $this->postJson(Api::url($this->ws, "tasks/{$secret['id']}/comments"), ['body' => refDoc($this->ws['id'], $target['id'])], Api::key())->assertCreated();
        expect(collect($this->getJson(Api::url($this->ws, "tasks/{$target['id']}/timeline"))->json('items'))->where('kind', 'task_ref'))->toHaveCount(2);
        $this->actingAs(Api::user($this->t['member2']));
        $theirs = collect($this->getJson(Api::url($this->ws, "tasks/{$target['id']}/timeline"))->json('items'))->where('kind', 'task_ref')->values();
        expect($theirs)->toHaveCount(1)->and(json_encode($theirs))->not->toContain('Secret source');
    });

    it('does not note a link to a task the author may not see, nor a link to itself', function () {
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine only'], Api::key())->assertCreated()->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $source = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'S', 'project_id' => $this->project['id'], 'section_id' => $this->todo], Api::key())->assertCreated()->json('data');
        $this->patchJson(Api::url($this->ws, "tasks/{$source['id']}"), ['description' => refDoc($this->ws['id'], $hidden['id'], $source['id'])], Api::ifMatchDescription(1, 1))->assertOk();

        $this->actingAs(Api::user($this->t['member']));
        expect(collect($this->getJson(Api::url($this->ws, "tasks/{$hidden['id']}/timeline"))->json('items'))->where('kind', 'task_ref'))->toHaveCount(0);
        expect(collect($this->getJson(Api::url($this->ws, "tasks/{$source['id']}/timeline"))->json('items'))->where('kind', 'task_ref'))->toHaveCount(0);
    });
});
