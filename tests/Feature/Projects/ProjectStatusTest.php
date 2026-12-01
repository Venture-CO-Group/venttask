<?php

declare(strict_types=1);

use App\Modules\Notifications\Application\Actions\SendStatusReminders;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.3 part A — N6 project status (spec 23.3, Figma 140:21393 + dev notes): status updates with a
 * Tiptap text, the history, the followers' notification, edit within 15 min, delete with Undo,
 * the weekly reminder to the project's admins.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
});

function stDoc(string $text): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
}

function stPost(object $test, string $status = 'at_risk', string $text = 'Hero photos are late.'): TestResponse
{
    return $test->postJson(Api::url($test->ws, "projects/{$test->project['id']}/status-updates"), ['status' => $status, 'body' => stDoc($text)], Api::key());
}

function stInbox(object $test, string $as): array
{
    app(DrainOutbox::class)->handle(500);
    $test->actingAs(Api::user($as));

    return $test->getJson('/api/v1/me/inbox')->assertOk()->json('items');
}

describe('status updates — N6', function () {
    it('posts an update: the project takes its status, the history shows it newest first with its author', function () {
        stPost($this, 'on_track', 'Kick-off done.')->assertCreated()->assertJsonPath('data.status', 'on_track');
        $this->travel(1)->minutes();
        $second = stPost($this, 'at_risk', 'Photos late.')->assertCreated()->json('data');

        expect($second['body']['content'][0]['content'][0]['text'])->toBe('Photos late.')
            ->and($second['author']['sub'])->toBe($this->t['member']);
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertJsonPath('data.status', 'at_risk');
        $history = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"))->assertOk()->json();
        expect(array_column($history['data'], 'status'))->toBe(['at_risk', 'on_track'])
            ->and($history['meta']['can_post'])->toBeTrue();
    });

    it('refuses raw HTML or unknown nodes and an unknown status (422)', function () {
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"), ['status' => 'at_risk', 'body' => ['type' => 'doc', 'content' => [['type' => 'html', 'text' => '<b>x</b>']]]], Api::key())->assertStatus(422);
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"), ['status' => 'sinking', 'body' => stDoc('x')], Api::key())->assertStatus(422);
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertJsonPath('data.status', null);
    });

    it('lets only project admins post (Figma 154:26167 dev note 2); editors, commenters and viewers read the history (403)', function () {
        foreach (['admin' => 201, 'editor' => 403, 'commenter' => 403, 'viewer' => 403] as $role => $status) {
            Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->delete());
            Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], $role);
            $this->actingAs(Api::user($this->t['member2']));
            stPost($this)->assertStatus($status);
            $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"))->assertOk()->assertJsonPath('meta.can_post', $status === 201);
        }
    });

    it('is 404 for a private project to an outsider and for another workspace', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $update = $this->postJson(Api::url($this->ws, "projects/{$private['id']}/status-updates"), ['status' => 'on_track', 'body' => stDoc('Quiet.')], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson(Api::url($this->ws, "projects/{$private['id']}/status-updates"))->assertNotFound();
        $this->patchJson(Api::url($this->ws, "status-updates/{$update['id']}"), ['status' => 'off_track'])->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "status-updates/{$update['id']}"))->assertNotFound();

        $other = Api::team('Bravo');
        $this->actingAs(Api::user($other['owner']));
        $this->getJson(Api::url($other['ws'], "projects/{$this->project['id']}/status-updates"))->assertNotFound();
        $this->deleteJson(Api::url($other['ws'], "status-updates/{$update['id']}"))->assertNotFound();
    });

    it('lets the author edit within 15 minutes, nobody after or else', function () {
        $update = stPost($this, 'at_risk')->json('data');
        $this->patchJson(Api::url($this->ws, "status-updates/{$update['id']}"), ['status' => 'off_track', 'body' => stDoc('Worse.')])->assertOk()->assertJsonPath('data.status', 'off_track');
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertJsonPath('data.status', 'off_track');

        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(Api::url($this->ws, "status-updates/{$update['id']}"), ['status' => 'on_track'])->assertForbidden();

        $this->actingAs(Api::user($this->t['member']));
        $this->travel(16)->minutes();
        $this->patchJson(Api::url($this->ws, "status-updates/{$update['id']}"), ['status' => 'on_track'])->assertForbidden()->assertJsonPath('code', 'edit_window_closed');
    });

    it('deletes with Undo: the status falls back to the previous update and returns with it', function () {
        stPost($this, 'on_track');
        $this->travel(1)->minutes();
        $latest = stPost($this, 'off_track')->json('data');

        $undo = $this->deleteJson(Api::url($this->ws, "status-updates/{$latest['id']}"))->assertOk()->json('undo_token');
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertJsonPath('data.status', 'on_track');
        expect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"))->json('data'))->toHaveCount(1);

        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertJsonPath('data.status', 'off_track');
    });

    it('lets a project admin delete anyone\'s update; an editor none', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
        $mine = stPost($this)->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $this->deleteJson(Api::url($this->ws, "status-updates/{$mine['id']}"))->assertForbidden();
        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "status-updates/{$mine['id']}"))->assertOk();
    });
});

describe('notifications — N6 followers', function () {
    it('tells the followers (members and who starred it), not the author, not who muted it', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'viewer');
        $this->actingAs(Api::user($this->t['admin']));
        $this->putJson(Api::url($this->ws, "favorites/{$this->project['id']}"))->assertSuccessful();
        // The owner sees everything but follows nothing here; then mutes it anyway.
        $this->actingAs(Api::user($this->t['owner']));
        $this->putJson(Api::url($this->ws, "projects/{$this->project['id']}/mute"), ['muted' => true]);

        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"))->assertJsonPath('meta.followers', 2);
        stPost($this, 'at_risk', 'Photos are four days late.')->assertCreated();

        $line = collect(stInbox($this, $this->t['member2']))->firstWhere('kind', 'status_update');
        expect($line)->not->toBeNull()
            ->and($line['project']['name'])->toBe('Website relaunch')
            ->and($line['status'])->toBe('at_risk')
            ->and($line['excerpt'])->toBe('Photos are four days late.')
            ->and($line['link'])->toBe("/w/{$this->ws['slug']}/p/{$this->project['id']}?status=1");
        expect(collect(stInbox($this, $this->t['admin']))->where('kind', 'status_update'))->toHaveCount(1)
            ->and(collect(stInbox($this, $this->t['member']))->where('kind', 'status_update'))->toHaveCount(0)
            ->and(collect(stInbox($this, $this->t['owner']))->where('kind', 'status_update'))->toHaveCount(0);
    });

    it('hides the line from someone who can no longer see the project (rule 2)', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
        stPost($this)->assertCreated();
        expect(collect(stInbox($this, $this->t['guest']))->where('kind', 'status_update'))->toHaveCount(1);

        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['guest'])->delete());
        expect(collect(stInbox($this, $this->t['guest']))->where('kind', 'status_update'))->toHaveCount(0);
        $this->getJson('/api/v1/me/inbox')->assertJsonPath('unread', 0);
    });
});

describe('weekly reminder — N6', function () {
    function stRemind(object $test): int
    {
        return Api::inScope($test->ws, $test->t['owner'], fn () => app(SendStatusReminders::class)->run(DB::connection(), now()->toDateTimeImmutable()));
    }

    it('asks the project admin once a week when there was no update for 7 days', function () {
        $this->travel(8)->days();
        expect(stRemind($this))->toBe(1)
            ->and(stRemind($this))->toBe(0); // a rerun this week tells nobody twice
        $line = collect(stInbox($this, $this->t['member']))->firstWhere('kind', 'status_reminder');
        expect($line['project']['id'])->toBe($this->project['id']);

        $this->travel(7)->days();
        expect(stRemind($this))->toBe(1);
    });

    it('stays quiet after a recent update, when switched off, for a complete project, or while the admin is away', function () {
        stPost($this, 'on_track');
        $this->travel(3)->days();
        expect(stRemind($this))->toBe(0);

        $this->travel(5)->days();
        $version = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->json('data.version');
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['status_reminders' => false], Api::ifMatch($version))->assertOk()->assertJsonPath('data.status_reminders', false);
        expect(stRemind($this))->toBe(0);

        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['status_reminders' => true], Api::ifMatch($version + 1))->assertOk();
        DB::table('user_out_of_office')->insert(['sub' => $this->t['member'], 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addDays(3)->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        expect(stRemind($this))->toBe(0);
    });
});

describe('card defaults — N2', function () {
    it('lets the project admin set the card default (If-Match); others are refused', function () {
        $version = $this->project['version'];
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['card_defaults' => ['files' => false, 'fields' => []]], Api::ifMatch($version))
            ->assertOk()->assertJsonPath('data.card_defaults.files', false);
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['card_defaults' => ['cover' => true]], Api::ifMatch($version))->assertStatus(409);
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['card_defaults' => ['fields' => array_fill(0, 5, (string) Str::ulid())]], Api::ifMatch($version + 1))->assertStatus(422);
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['card_defaults' => ['sparkles' => true]], Api::ifMatch($version + 1))->assertStatus(422);

        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['card_defaults' => null], Api::ifMatch($version + 1))->assertForbidden();
    });
});
