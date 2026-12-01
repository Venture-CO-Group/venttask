<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.6 E1 — project messages (spec 23.6, Figma 144:23287 + dev notes): posts in Tiptap (allowlist,
 * @mention, # task links), replies one level deep, reactions, pinning (project admin), edit and
 * delete by the author with Undo, the followers' notification, private with the project (rule 2).
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
});

function pmDoc(string $text, array $extra = []): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text], ...$extra]]]];
}

function pmPost(object $test, string $text = 'Client sent the hero photos.', array $extra = [], ?string $project = null): TestResponse
{
    return $test->postJson(Api::url($test->ws, 'projects/'.($project ?? $test->project['id']).'/posts'), ['body' => pmDoc($text, $extra)], Api::key());
}

function pmFeed(object $test, ?string $project = null): array
{
    return $test->getJson(Api::url($test->ws, 'projects/'.($project ?? $test->project['id']).'/posts'))->assertOk()->json();
}

function pmInbox(object $test, string $as): array
{
    app(DrainOutbox::class)->handle(500);
    $test->actingAs(Api::user($as));

    return $test->getJson('/api/v1/me/inbox')->assertOk()->json('items');
}

describe('posts — E1', function () {
    it('posts a message: the feed shows it newest first with its author, body and abilities', function () {
        pmPost($this, 'First.')->assertCreated()->assertJsonPath('data.author.sub', $this->t['member']);
        $this->travel(1)->minutes();
        $second = pmPost($this, 'Second.')->assertCreated()->json('data');

        $feed = pmFeed($this);
        expect(array_map(fn ($p) => $p['body']['content'][0]['content'][0]['text'], $feed['data']))->toBe(['Second.', 'First.'])
            ->and($feed['data'][0]['id'])->toBe($second['id'])
            ->and($feed['data'][0]['version'])->toBe(1)
            ->and($feed['data'][0]['can'])->toMatchArray(['edit' => true, 'delete' => true, 'react' => true, 'reply' => true])
            ->and($feed['meta']['can_post'])->toBeTrue();
    });

    it('refuses raw HTML, unknown nodes and an empty body (422) and keeps only the allowlist', function () {
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'html', 'text' => '<b>x</b>']]]], Api::key())->assertStatus(422);
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]]], Api::key())->assertStatus(422);
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => '<p>hi</p>'], Api::key())->assertStatus(422);
        // A javascript: link loses its link, an unknown attribute is dropped.
        $post = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'attrs' => ['onclick' => 'x'], 'content' => [['type' => 'text', 'text' => 'Go', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]]]]]]], Api::key())->assertCreated()->json('data');
        expect($post['body']['content'][0])->toEqual(['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Go']]]);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_posts')->count()))->toBe(1);
    });

    it('keeps task links of this workspace and mentions of its members only', function () {
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Homepage hero visual', 'project_id' => $this->project['id']], Api::key())->json('data');
        $post = pmPost($this, 'Use them in ', [
            ['type' => 'taskRef', 'attrs' => ['id' => $task['id'], 'workspace' => $this->ws['id']]],
            ['type' => 'mention', 'attrs' => ['id' => $this->t['member2'], 'label' => 'Dóra']],
            ['type' => 'mention', 'attrs' => ['id' => 'stranger', 'label' => 'Stranger']],
        ])->assertCreated()->json('data');
        $nodes = $post['body']['content'][0]['content'];
        expect(array_column($nodes, 'type'))->toBe(['text', 'taskRef', 'mention', 'text'])
            ->and($nodes[3]['text'])->toBe('@Stranger');
    });

    it('lets commenters and up post, react and reply; viewers read only (403)', function () {
        foreach (['editor' => 201, 'commenter' => 201, 'viewer' => 403] as $role => $status) {
            Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->delete());
            Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], $role);
            $this->actingAs(Api::user($this->t['member2']));
            pmPost($this)->assertStatus($status);
            expect(pmFeed($this)['meta']['can_post'])->toBe($status === 201);
        }
    });

    it('lets the author edit with If-Match: a stale version is 409 with the current post', function () {
        $post = pmPost($this, 'Draft.')->json('data');
        $this->patchJson(Api::url($this->ws, "posts/{$post['id']}"), ['body' => pmDoc('No If-Match.')])->assertStatus(428);
        $this->patchJson(Api::url($this->ws, "posts/{$post['id']}"), ['body' => pmDoc('Final.')], Api::ifMatch(1))->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.edited', true);
        $this->patchJson(Api::url($this->ws, "posts/{$post['id']}"), ['body' => pmDoc('Late.')], Api::ifMatch(1))->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')->assertJsonPath('current.version', 2);

        // Nobody else edits it — not even the project admin.
        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(Api::url($this->ws, "posts/{$post['id']}"), ['body' => pmDoc('Mine now.')], Api::ifMatch(2))->assertForbidden();
    });

    it('deletes for the author or a project admin with Undo; the post comes back with its replies and pin', function () {
        $post = pmPost($this, 'Oops.')->json('data');
        $this->postJson(Api::url($this->ws, "posts/{$post['id']}/replies"), ['body' => pmDoc('Reply.')], Api::key())->assertCreated();
        $this->actingAs(Api::user($this->t['member2']));
        $this->deleteJson(Api::url($this->ws, "posts/{$post['id']}"))->assertForbidden();

        $this->actingAs(Api::user($this->t['member']));
        $undo = $this->deleteJson(Api::url($this->ws, "posts/{$post['id']}"))->assertOk()->json('undo_token');
        expect(pmFeed($this)['data'])->toBe([]);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        $feed = pmFeed($this);
        expect($feed['data'][0]['id'])->toBe($post['id'])->and($feed['data'][0]['replies'])->toHaveCount(1);

        // The project admin may delete anyone's post.
        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "posts/{$post['id']}"))->assertOk();
    });

    it('pins for project admins only, the pinned one leads the feed, unpin puts it back', function () {
        $old = pmPost($this, 'Old but important.')->json('data');
        $this->travel(1)->minutes();
        pmPost($this, 'New.')->assertCreated();
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
        $this->actingAs(Api::user($this->t['member2']));
        $this->putJson(Api::url($this->ws, "posts/{$old['id']}/pin"))->assertForbidden();

        $this->actingAs(Api::user($this->t['member'])); // the project's creator: its admin
        $this->putJson(Api::url($this->ws, "posts/{$old['id']}/pin"))->assertOk();
        $feed = pmFeed($this);
        expect($feed['data'][0]['id'])->toBe($old['id'])->and($feed['data'][0]['pinned'])->toBeTrue();
        $this->deleteJson(Api::url($this->ws, "posts/{$old['id']}/pin"))->assertOk();
        expect(pmFeed($this)['data'][1]['id'])->toBe($old['id']);
    });

    it('reacts with the fixed set, once per person and emoji', function () {
        $post = pmPost($this)->json('data');
        $this->putJson(Api::url($this->ws, "posts/{$post['id']}/reactions"), ['emoji' => '👍'])->assertOk();
        $this->putJson(Api::url($this->ws, "posts/{$post['id']}/reactions"), ['emoji' => '👍'])->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        $this->putJson(Api::url($this->ws, "posts/{$post['id']}/reactions"), ['emoji' => '👍'])->assertOk();
        $this->putJson(Api::url($this->ws, "posts/{$post['id']}/reactions"), ['emoji' => '💩'])->assertNotFound();
        // M6.10: `people` (who reacted, for the tooltip) came along — a /v1 extension.
        $without = fn (array $rs): array => array_map(fn (array $r): array => array_diff_key($r, ['people' => 1]), $rs);
        $reactions = pmFeed($this)['data'][0]['reactions'];
        expect($without($reactions))->toBe([['emoji' => '👍', 'count' => 2, 'mine' => true]])->and($reactions[0]['people'])->toHaveCount(2);
        $this->deleteJson(Api::url($this->ws, "posts/{$post['id']}/reactions"), ['emoji' => '👍'])->assertOk();
        expect($without(pmFeed($this)['data'][0]['reactions']))->toBe([['emoji' => '👍', 'count' => 1, 'mine' => false]]);
    });

    it('replies one level deep: in the comments table with post_id, edit with If-Match, delete with Undo', function () {
        $post = pmPost($this)->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $reply = $this->postJson(Api::url($this->ws, "posts/{$post['id']}/replies"), ['body' => pmDoc('On it.')], Api::key())->assertCreated()->json('data');
        expect((array) Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('comments')->where('id', $reply['id'])->first()))->toMatchArray(['post_id' => $post['id'], 'task_id' => null]);
        // A reply is not a task comment: the task comment routes do not know it.
        $this->patchJson(Api::url($this->ws, "comments/{$reply['id']}"), ['body' => pmDoc('x')], Api::ifMatch(1))->assertNotFound();

        $this->patchJson(Api::url($this->ws, "replies/{$reply['id']}"), ['body' => pmDoc('On it, tomorrow.')], Api::ifMatch(1))->assertOk();
        $this->patchJson(Api::url($this->ws, "replies/{$reply['id']}"), ['body' => pmDoc('Stale.')], Api::ifMatch(1))->assertStatus(409);
        $replies = pmFeed($this)['data'][0]['replies'];
        expect($replies[0]['body']['content'][0]['content'][0]['text'])->toBe('On it, tomorrow.')->and($replies[0]['author']['sub'])->toBe($this->t['member2']);

        $undo = $this->deleteJson(Api::url($this->ws, "replies/{$reply['id']}"))->assertOk()->json('undo_token');
        expect(pmFeed($this)['data'][0]['replies'])->toBe([]);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect(pmFeed($this)['data'][0]['replies'])->toHaveCount(1);
    });

    it('shows the project status updates in the feed as "status" items, the latest pinned', function () {
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"), ['status' => 'on_track', 'body' => pmDoc('Design done.')], Api::key())->assertCreated();
        $this->travel(1)->minutes();
        pmPost($this, 'Hello.')->assertCreated();
        $feed = pmFeed($this);
        expect($feed['data'][0])->toMatchArray(['type' => 'status', 'status' => 'on_track', 'pinned' => true])
            ->and($feed['data'][1]['type'])->toBe('post');
    });

    it('is private with a private project: 404 to an outsider and to another workspace', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $post = pmPost($this, 'Quiet.', [], $private['id'])->json('data');
        $reply = $this->postJson(Api::url($this->ws, "posts/{$post['id']}/replies"), ['body' => pmDoc('Shh.')], Api::key())->json('data');

        foreach (['member2', 'guest'] as $outsider) {
            $this->actingAs(Api::user($this->t[$outsider]));
            $this->getJson(Api::url($this->ws, "projects/{$private['id']}/posts"))->assertNotFound();
            pmPost($this, 'In?', [], $private['id'])->assertNotFound();
            $this->patchJson(Api::url($this->ws, "posts/{$post['id']}"), ['body' => pmDoc('x')], Api::ifMatch(1))->assertNotFound();
            $this->deleteJson(Api::url($this->ws, "posts/{$post['id']}"))->assertNotFound();
            $this->putJson(Api::url($this->ws, "posts/{$post['id']}/pin"))->assertNotFound();
            $this->putJson(Api::url($this->ws, "posts/{$post['id']}/reactions"), ['emoji' => '👍'])->assertNotFound();
            $this->postJson(Api::url($this->ws, "posts/{$post['id']}/replies"), ['body' => pmDoc('x')], Api::key())->assertNotFound();
            $this->deleteJson(Api::url($this->ws, "replies/{$reply['id']}"))->assertNotFound();
        }
        $other = Api::team('Bravo');
        $this->actingAs(Api::user($other['owner']));
        $this->getJson(Api::url($other['ws'], "projects/{$this->project['id']}/posts"))->assertNotFound();
        $this->deleteJson(Api::url($other['ws'], "posts/{$post['id']}"))->assertNotFound();
    });
});

describe('notifications — E1', function () {
    it('tells the followers (members and who starred it) once, the mentioned as a mention, not the author', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
        $this->actingAs(Api::user($this->t['admin']));
        $this->putJson(Api::url($this->ws, "favorites/{$this->project['id']}"))->assertSuccessful();
        $this->actingAs(Api::user($this->t['member']));
        expect(pmFeed($this)['meta']['followers'])->toBe(2);

        $post = pmPost($this, 'Kick-off ', [['type' => 'mention', 'attrs' => ['id' => $this->t['member2'], 'label' => 'Dóra']]])->json('data');
        $mine = pmInbox($this, $this->t['member2']);
        expect(array_column($mine, 'kind'))->toBe(['post_mentioned'])
            ->and($mine[0]['project']['id'])->toBe($this->project['id'])
            ->and($mine[0]['link'])->toBe("/w/{$this->ws['slug']}/p/{$this->project['id']}/messages?post={$post['id']}");
        expect(array_column(pmInbox($this, $this->t['admin']), 'kind'))->toBe(['project_post'])
            ->and(pmInbox($this, $this->t['member']))->toBe([]);
    });

    it('tells the post author about a reply and the reply\'s mentions; respects the settings', function () {
        $post = pmPost($this)->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'commenter');
        pmInbox($this, $this->t['member2']); // the post itself
        $this->actingAs(Api::user($this->t['member2']));
        $this->putJson('/api/v1/me/notification-settings', ['events' => ['messages' => ['app' => false, 'email' => false, 'digest' => false]]])->assertSuccessful();
        $this->postJson(Api::url($this->ws, "posts/{$post['id']}/replies"), ['body' => pmDoc('Seen.')], Api::key())->assertCreated();
        expect(array_column(pmInbox($this, $this->t['member']), 'kind'))->toBe(['post_reply']);

        // member2 turned "Project messages" off: since M6.10 (Figma 160:26332) the Inbox is always on —
        // a new post still reaches their Inbox, but no other channel.
        // (The first post, before the change, was e-mailed — the immediate e-mail stays, closing review I4.)
        $deliveries = fn (): int => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notification_deliveries')->where('sub', $this->t['member2'])->count());
        $before = $deliveries();
        $this->actingAs(Api::user($this->t['member']));
        pmPost($this, 'Another.')->assertCreated();
        expect(array_filter(pmInbox($this, $this->t['member2']), fn ($n) => $n['kind'] === 'project_post'))->toHaveCount(2)
            ->and($deliveries())->toBe($before);
    });

    it('drops the line once the project is no longer visible to the reader', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
        pmPost($this)->assertCreated();
        expect(pmInbox($this, $this->t['member2']))->toHaveCount(1);
        $this->actingAs(Api::user($this->t['member']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch(1))->assertOk();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->delete());
        expect(pmInbox($this, $this->t['member2']))->toBe([]);
    });
});
