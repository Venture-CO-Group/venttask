<?php

declare(strict_types=1);

use App\Modules\Collaboration\Application\Actions\PurgeDeletedComments;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M2.1 (spec 8.2, Figma 114:4199): comments, mentions, reactions, pinning, the task timeline with
 * its append-only activity, the description — all allowlisted Tiptap JSON, never HTML.
 */
function say(string $text, array $extra = []): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text], ...$extra]]]];
}

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'visibility' => 'private'])->assertCreated()->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'commenter');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
    $this->task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero copy', 'project_id' => $this->project['id']])->assertCreated()->json('data');
});

function comment(object $test, string $as, array $body): TestResponse
{
    $test->actingAs(Api::user($as));

    return $test->withHeaders(Api::key())->postJson(Api::url($test->ws, "tasks/{$test->task['id']}/comments"), ['body' => $body]);
}

function timeline(object $test, string $query = ''): array
{
    return $test->getJson(Api::url($test->ws, "tasks/{$test->task['id']}/timeline{$query}"))->assertOk()->json();
}

describe('comments — M2.1', function () {
    it('posts a comment with a mention; the timeline shows it with its author', function () {
        comment($this, $this->t['member2'], say('Ready, ', [['type' => 'mention', 'attrs' => ['id' => $this->t['member'], 'label' => 'Bence']]]))->assertCreated();

        $line = collect(timeline($this)['items'])->firstWhere('type', 'comment');
        expect($line['author']['sub'])->toBe($this->t['member2'])
            ->and($line['body']['content'][0]['content'][1])->toBe(['type' => 'mention', 'attrs' => ['id' => $this->t['member'], 'label' => 'Bence']])
            ->and(DB::table('mentions')->where('sub', $this->t['member'])->count())->toBe(0); // RLS: no scope here…
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('mentions')->where('sub', $this->t['member'])->count()))->toBe(1);
    });

    it('lets commenters and up comment; a viewer gets 403, someone who cannot see the task 404', function () {
        comment($this, $this->t['guest'], say('hi'))->assertForbidden();
        comment($this, $this->t['admin'], say('hi'))->assertCreated(); // workspace admins are project admins

        $stranger = Tenancy::sub();
        Tenancy::profile($stranger);
        Tenancy::join($this->ws, $stranger, 'member'); // a member of the workspace, not of the private project
        comment($this, $stranger, say('hi'))->assertNotFound();
        $this->actingAs(Api::user($stranger));
        $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/timeline"))->assertNotFound();
    });

    it('refuses raw HTML and empty bodies; a javascript: link loses its link', function () {
        comment($this, $this->t['owner'], ['type' => 'doc', 'content' => [['type' => 'html', 'content' => '<img src=x onerror=alert(1)>']]])
            ->assertUnprocessable()->assertJsonPath('errors.body.0', 'errors.rich_text_invalid');
        comment($this, $this->t['owner'], ['type' => 'doc', 'content' => [['type' => 'paragraph']]])->assertUnprocessable();
        comment($this, $this->t['owner'], say('click', []))->assertCreated();
        comment($this, $this->t['owner'], ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'here', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]]]]]])->assertCreated();

        $last = collect(timeline($this)['items'])->where('type', 'comment')->last();
        expect($last['body']['content'][0]['content'][0])->toEqual(['type' => 'text', 'text' => 'here']);
    });

    it('keeps the text as typed — a node that is only a space is not trimmed away (Tiptap sends those)', function () {
        $body = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Looks good '], ['type' => 'mention', 'attrs' => ['id' => $this->t['member'], 'label' => 'Bence']], ['type' => 'text', 'text' => ' '],
        ]]]];
        comment($this, $this->t['owner'], $body)->assertCreated();
        expect(collect(timeline($this)['items'])->where('type', 'comment')->last()['body']['content'][0]['content'][2])->toEqual(['type' => 'text', 'text' => ' ']);
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['title' => '  Trimmed  '], Api::ifMatch(1))->assertOk()->assertJsonPath('data.title', 'Trimmed');
    });

    it('lets only the author edit (If-Match, 409 when stale), and marks it edited', function () {
        $id = comment($this, $this->t['member2'], say('first'))->assertCreated()->json('data.id');
        $this->actingAs(Api::user($this->t['member']));
        $this->patchJson(Api::url($this->ws, "comments/{$id}"), ['body' => say('hijack')], Api::ifMatch(1))->assertForbidden();

        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, "comments/{$id}"), ['body' => say('second')])->assertStatus(428);
        $this->patchJson(Api::url($this->ws, "comments/{$id}"), ['body' => say('second')], Api::ifMatch(1))->assertOk();
        $this->patchJson(Api::url($this->ws, "comments/{$id}"), ['body' => say('third')], Api::ifMatch(1))->assertStatus(409);

        $line = collect(timeline($this)['items'])->firstWhere('id', $id);
        expect($line['edited'])->toBeTrue()->and($line['body']['content'][0]['content'][0]['text'])->toBe('second');
    });

    it('keeps a deleted comment\'s place without its body; Undo brings it back; only the author or an admin deletes', function () {
        $id = comment($this, $this->t['member2'], say('oops'))->assertCreated()->json('data.id');
        $this->actingAs(Api::user($this->t['member']));
        $this->deleteJson(Api::url($this->ws, "comments/{$id}"))->assertForbidden();

        $this->actingAs(Api::user($this->t['member2']));
        $token = $this->deleteJson(Api::url($this->ws, "comments/{$id}"))->assertOk()->json('undo_token');
        $line = collect(timeline($this)['items'])->firstWhere('id', $id);
        expect($line['deleted'])->toBeTrue()->and($line['body'])->toBeNull()->and(timeline($this)['comment_count'])->toBe(0);

        $this->postJson("/api/v1/undo/{$token}")->assertOk();
        expect(collect(timeline($this)['items'])->firstWhere('id', $id)['body']['content'][0]['content'][0]['text'])->toBe('oops');

        $this->actingAs(Api::user($this->t['admin']));
        $this->deleteJson(Api::url($this->ws, "comments/{$id}"))->assertOk();
    });

    it('pins (editors), reacts (commenters), with a fixed set of emoji', function () {
        $id = comment($this, $this->t['member2'], say('pin me'))->assertCreated()->json('data.id');
        $this->putJson(Api::url($this->ws, "comments/{$id}/pin"))->assertForbidden(); // a commenter
        $this->putJson(Api::url($this->ws, "comments/{$id}/reactions"), ['emoji' => '👍'])->assertOk();
        $this->putJson(Api::url($this->ws, "comments/{$id}/reactions"), ['emoji' => '👍'])->assertOk(); // once
        $this->putJson(Api::url($this->ws, "comments/{$id}/reactions"), ['emoji' => '<script>'])->assertNotFound();

        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "comments/{$id}/pin"))->assertOk();
        $this->putJson(Api::url($this->ws, "comments/{$id}/reactions"), ['emoji' => '👍'])->assertOk();

        $view = timeline($this);
        expect($view['pinned'][0]['id'])->toBe($id)
            ->and($view['pinned'][0]['reactions'])->toBe([['emoji' => '👍', 'count' => 2, 'mine' => true]]);

        $this->deleteJson(Api::url($this->ws, "comments/{$id}/reactions"), ['emoji' => '👍'])->assertOk();
        expect(timeline($this)['pinned'][0]['reactions'])->toBe([['emoji' => '👍', 'count' => 1, 'mine' => false]]);
    });
});

it('drops the words of a comment deleted 30 days ago; its place stays', function () {
    $id = comment($this, $this->t['owner'], say('secret plan', [['type' => 'mention', 'attrs' => ['id' => $this->t['member'], 'label' => 'B']]]))->assertCreated()->json('data.id');
    $this->putJson(Api::url($this->ws, "comments/{$id}/reactions"), ['emoji' => '👍'])->assertOk();
    $this->deleteJson(Api::url($this->ws, "comments/{$id}"))->assertOk();
    $this->travel(31)->days();

    // (The command finds the workspaces on the owner connection, outside this test's transaction.)
    expect(app(PurgeDeletedComments::class)->workspace($this->ws['id'], now()->subDays(30)))->toBe(1);
    $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('comments')->where('id', $id)->first());
    expect($row->body)->toBeNull()->and($row->body_text)->toBeNull()->and($row->deleted_at)->not->toBeNull()
        ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('mentions')->where('comment_id', $id)->count() + DB::table('comment_reactions')->where('comment_id', $id)->count()))->toBe(0);
});

describe('activity and description — M2.1', function () {
    it('writes every change of a task as a timeline line, and the lines cannot be changed', function () {
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['due_on' => '2026-12-05', 'assignee_sub' => $this->t['member']], Api::ifMatch(1))->assertOk();

        $lines = collect(timeline($this)['items'])->where('type', 'activity')->values();
        expect($lines->pluck('kind')->all())->toBe(['created', 'updated'])
            ->and($lines[1]['before'])->toEqual(['assignee_sub' => null, 'assignees' => [], 'due_on' => null])
            ->and($lines[1]['after'])->toEqual(['assignee_sub' => $this->t['member'], 'assignees' => [$this->t['member']], 'due_on' => '2026-12-05'])
            ->and($lines[1]['people'])->toHaveKey($this->t['member'])
            ->and(timeline($this, '?filter=comments')['items'])->toBe([]);

        expect(fn () => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('activities')->where('task_id', $this->task['id'])->update(['kind' => 'forged'])))
            ->toThrow(QueryException::class);
    });

    it('saves an allowlisted description; the timeline says it changed without copying it', function () {
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => say('Plan: ship it')], Api::ifMatchDescription(1, 1))->assertOk()
            ->assertJsonPath('data.description.content.0.content.0.text', 'Plan: ship it');
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'iframe']]]], Api::ifMatchDescription(2, 2))
            ->assertUnprocessable()->assertJsonPath('errors.description.0', 'errors.rich_text_invalid');

        $line = collect(timeline($this)['items'])->where('type', 'activity')->last();
        expect($line['description'])->toBeTrue()->and(json_encode($line))->not->toContain('ship it');
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]]], Api::ifMatchDescription(2, 2))
            ->assertOk()->assertJsonPath('data.description', null);
    });

    it('counts live comments on the board', function () {
        comment($this, $this->t['owner'], say('one'))->assertCreated();
        $id = comment($this, $this->t['owner'], say('two'))->assertCreated()->json('data.id');
        $this->deleteJson(Api::url($this->ws, "comments/{$id}"))->assertOk();

        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->assertOk()->assertJsonPath('data.0.comments', 1);
    });
});
