<?php

declare(strict_types=1);

use App\Modules\Notifications\Application\Actions\Notify;
use App\Modules\Notifications\Application\Actions\NotifyDueTasks;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M2.3 (spec 10, Figma 112:2959 / 117:8741): who hears about what, in an Inbox across every
 * workspace. Delivered from the outbox, once per event; never about one's own action, never
 * about what one cannot see.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-26 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'])->assertCreated()->json('data');
    $this->task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero copy', 'project_id' => $this->project['id']])->assertCreated()->json('data');
    deliver();
});

function deliver(): void
{
    app(DrainOutbox::class)->handle(500);
}

function inbox(object $test, string $as, string $query = ''): array
{
    $test->actingAs(Api::user($as));

    return $test->getJson('/api/v1/me/inbox'.$query)->assertOk()->json();
}

function sayTo(string $text, ?string $mention = null): array
{
    $inline = [['type' => 'text', 'text' => $text]];
    if ($mention !== null) {
        $inline[] = ['type' => 'mention', 'attrs' => ['id' => $mention, 'label' => 'You']];
    }

    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $inline]]];
}

function patchTask(object $test, array $changes): void
{
    $version = Api::inScope($test->ws, $test->t['owner'], fn () => (int) DB::table('tasks')->where('id', $test->task['id'])->value('version'));
    $test->patchJson(Api::url($test->ws, "tasks/{$test->task['id']}"), $changes, Api::ifMatch($version))->assertOk();
}

describe('who hears about what — M2.3', function () {
    it('tells the new assignee, never the one who assigned', function () {
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        deliver();

        $mine = inbox($this, $this->t['member']);
        expect($mine['unread'])->toBe(1)
            ->and($mine['items'][0])->toMatchArray(['kind' => 'assigned', 'read' => false])
            ->and($mine['items'][0]['task']['title'])->toBe('Hero copy')
            ->and($mine['items'][0]['actor']['sub'])->toBe($this->t['owner'])
            ->and($mine['items'][0]['workspace']['id'])->toBe($this->ws['id'])
            ->and(inbox($this, $this->t['owner'])['items'])->toBe([]);
    });

    it('tells the mentioned that they were mentioned, and the other followers that someone commented', function () {
        patchTask($this, ['assignee_sub' => $this->t['member']]); // member follows now too
        deliver();
        $this->actingAs(Api::user($this->t['member2']));
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/comments"), ['body' => sayTo('Look ', $this->t['member'])])->assertCreated();
        deliver();

        $member = collect(inbox($this, $this->t['member'])['items'])->pluck('kind')->all();
        $owner = collect(inbox($this, $this->t['owner'])['items']);
        expect($member)->toBe(['mentioned', 'assigned'])
            ->and($owner->pluck('kind')->all())->toBe(['commented'])
            ->and($owner[0]['excerpt'])->toBe('Look @You')
            ->and(inbox($this, $this->t['member2'])['items'])->toBe([]); // the author
    });

    it('tells followers when the task is completed, reopened or rescheduled', function () {
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        $this->actingAs(Api::user($this->t['owner']));
        patchTask($this, ['completed' => true]);
        patchTask($this, ['due_on' => '2026-12-01']);
        deliver();

        expect(collect(inbox($this, $this->t['member'])['items'])->pluck('kind')->all())->toBe(['due_changed', 'completed', 'assigned']);
    });

    it('tells nobody about a task they cannot see — a mention in a private project stays words', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $private = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'])->assertCreated()->json('data');
        $task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Secret plan', 'project_id' => $private['id']])->assertCreated()->json('data');
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "tasks/{$task['id']}/comments"), ['body' => sayTo('fyi ', $this->t['member'])])->assertCreated();
        deliver();

        expect(inbox($this, $this->t['member'])['items'])->toBe([]);
    });

    it('never counts a line about a task that turned private since', function () {
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        deliver();
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson('/api/v1/me/inbox/count')->assertOk()->assertJsonPath('unread', 1);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['visibility' => 'private']));
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->delete());
        $this->getJson('/api/v1/me/inbox/count')->assertOk()->assertJsonPath('unread', 0);
    });

    it('writes each line once, however often the event is delivered', function () {
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        deliver();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('outbox')->update(['dispatched_at' => null]));
        deliver();
        app(Notify::class); // (container resolves)

        expect(inbox($this, $this->t['member'])['items'])->toHaveCount(1);
    });

    it('keeps a muted project to the Inbox only, and keeps the Inbox on for every event (M6.10, Figma 160:26609)', function () {
        $this->actingAs(Api::user($this->t['member']));
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('push_subscriptions')->insert([
            'id' => (string) Str::ulid(), 'sub' => $this->t['member'], 'endpoint_hash' => str_repeat('a', 64),
            'endpoint_encrypted' => 'x', 'keys_encrypted' => 'x', 'created_at' => now(),
        ]));
        $this->putJson(Api::url($this->ws, "projects/{$this->project['id']}/mute"))->assertOk();
        $this->getJson(Api::url($this->ws, 'me/notification-mutes'))->assertOk()->assertJsonPath('data', [$this->project['id']]);
        $this->actingAs(Api::user($this->t['owner']));
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        deliver();
        $items = inbox($this, $this->t['member'])['items'];
        expect(collect($items)->pluck('kind')->all())->toBe(['assigned'])
            ->and($items[0]['muted'])->toBeTrue()
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notification_deliveries')->where('sub', $this->t['member'])->count()))->toBe(0);

        // The Inbox cannot be switched off for any event any more (it is the source of truth).
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/notification-settings', ['events' => ['followed' => ['app' => false, 'push' => true, 'digest' => true]]])->assertOk()
            ->assertJsonPath('data.events.followed', ['app' => true, 'email' => false, 'digest' => true, 'push' => true]);
        $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}/mute"))->assertOk();
        $this->getJson(Api::url($this->ws, 'me/notification-mutes'))->assertOk()->assertJsonPath('data', []);
        $this->actingAs(Api::user($this->t['owner']));
        patchTask($this, ['assignee_sub' => $this->t['member2']]);
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        deliver();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notification_deliveries')->where('sub', $this->t['member'])->where('channel', 'push')->count()))->toBe(1);
    });

    it('tells me about my own actions only when I ask for it (M6.10 extra 6, off by default)', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $this->getJson('/api/v1/me/notification-settings')->assertOk()
            ->assertJsonPath('data.more', ['follow_own_projects' => true, 'own_actions' => false]);
        patchTask($this, ['assignee_sub' => $this->t['owner']]);
        deliver();
        expect(inbox($this, $this->t['owner'])['items'])->toBe([]);

        $this->putJson('/api/v1/me/notification-settings', ['more' => ['own_actions' => true]])->assertOk()->assertJsonPath('data.more.own_actions', true);
        patchTask($this, ['assignee_sub' => null]);
        patchTask($this, ['assignee_sub' => $this->t['owner']]);
        deliver();
        expect(collect(inbox($this, $this->t['owner'])['items'])->pluck('kind')->all())->toBe(['assigned']);
    });

    it('lets me see only my own mutes, and 404s another workspace\'s', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "projects/{$this->project['id']}/mute"))->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson(Api::url($this->ws, 'me/notification-mutes'))->assertOk()->assertJsonPath('data', []);
        $other = Tenancy::workspace('Elsewhere', [Tenancy::sub() => 'owner']);
        $this->getJson("/api/v1/w/{$other['slug']}/me/notification-mutes")->assertNotFound();
    });

    it('tells what each change did, even when several are delivered together', function () {
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        deliver();
        $this->actingAs(Api::user($this->t['owner']));
        patchTask($this, ['completed' => true]);
        patchTask($this, ['completed' => false]);
        deliver();

        expect(collect(inbox($this, $this->t['member'])['items'])->pluck('kind')->all())->toBe(['reopened', 'completed', 'assigned']);
    });

    it('counts "today" in the assignee\'s own day and waits for their morning', function (string $zone, string $at, array $kinds) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        $this->actingAs(Api::user($this->t['owner']));
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Report', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member'], 'due_on' => '2026-11-26'])->assertCreated();
        Api::inScope($this->ws, $this->t['owner'], fn () => app(NotifyDueTasks::class)->run(DB::connection(), new DateTimeImmutable($at)));
        deliver();

        expect(collect(inbox($this, $this->t['member'], '?filter=due')['items'])->pluck('kind')->all())->toBe($kinds);
    })->with([
        'Budapest, 09:30 there on the 26th' => ['Europe/Budapest', '2026-11-26 08:30:00 UTC', ['due_today']],
        'Budapest, still 07:30 there' => ['Europe/Budapest', '2026-11-26 06:30:00 UTC', []],
        'Mexico City, the evening of the 25th there: due tomorrow' => ['America/Mexico_City', '2026-11-26 02:00:00 UTC', ['due_tomorrow']],
        'Mexico City, 03:00 there on the 26th: not yet' => ['America/Mexico_City', '2026-11-26 09:00:00 UTC', []],
        'UTC, the morning after: overdue' => ['UTC', '2026-11-27 08:00:00 UTC', ['overdue']],
    ]);

    it('refuses nonsense settings', function () {
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['time' => '25:00', 'days' => [9]]])->assertUnprocessable();
    });

    it('tells the assignee about tasks due tomorrow, today and overdue — once a day', function () {
        $this->actingAs(Api::user($this->t['owner']));
        foreach (['Tomorrow' => '2026-11-27', 'Today' => '2026-11-26', 'Late' => '2026-11-25', 'Later' => '2026-12-20'] as $title => $due) {
            $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member'], 'due_on' => $due])->assertCreated();
        }
        $run = fn () => Api::inScope($this->ws, $this->t['owner'], fn () => app(NotifyDueTasks::class)->run(DB::connection(), new DateTimeImmutable('2026-11-26 09:00:00 UTC')));
        expect($run())->toBe(3)->and($run())->toBe(0);
        deliver();

        $due = collect(inbox($this, $this->t['member'], '?filter=due')['items'])->pluck('task.title', 'kind')->all();
        expect($due)->toMatchArray(['due_tomorrow' => 'Tomorrow', 'due_today' => 'Today', 'overdue' => 'Late']);
    });
});

describe('the Inbox — M2.3', function () {
    it('spans every workspace I belong to, and narrows to one', function () {
        $other = Tenancy::workspace('Other', [$this->t['owner'] => 'owner', $this->t['member'] => 'member']);
        $otherProject = Api::inScope($other, $this->t['owner'], fn () => null);
        $this->actingAs(Api::user($this->t['owner']));
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        $p = $this->withHeaders(Api::key())->postJson(Api::url($other, 'projects'), ['name' => 'Elsewhere'])->assertCreated()->json('data');
        $this->withHeaders(Api::key())->postJson(Api::url($other, 'tasks'), ['title' => 'Over there', 'project_id' => $p['id'], 'assignee_sub' => $this->t['member']])->assertCreated();
        deliver();

        expect(collect(inbox($this, $this->t['member'])['items'])->pluck('task.title')->all())->toBe(['Over there', 'Hero copy'])
            ->and(collect(inbox($this, $this->t['member'], '?workspace='.$other['id'])['items'])->pluck('task.title')->all())->toBe(['Over there']);
        $this->getJson('/api/v1/me/inbox?workspace='.Tenancy::workspace('Stranger', [$this->t['owner'] => 'owner'])['id'])->assertNotFound();
    });

    it('marks read, done (archived), later (until tomorrow morning) and all read — only my own lines', function () {
        patchTask($this, ['assignee_sub' => $this->t['member']]);
        $this->actingAs(Api::user($this->t['owner']));
        patchTask($this, ['completed' => true]);
        deliver();
        [$completed, $assigned] = inbox($this, $this->t['member'])['items'];

        $this->postJson("/api/v1/me/inbox/{$assigned['id']}/read")->assertOk();
        expect(inbox($this, $this->t['member'])['unread'])->toBe(1);
        $this->postJson("/api/v1/me/inbox/{$completed['id']}/later")->assertOk();
        expect(inbox($this, $this->t['member'])['items'])->toHaveCount(1);
        $this->travel(1)->days();
        expect(inbox($this, $this->t['member'])['items'])->toHaveCount(2);

        $this->postJson("/api/v1/me/inbox/{$assigned['id']}/done")->assertOk();
        expect(collect(inbox($this, $this->t['member'], '?filter=archived')['items'])->pluck('id')->all())->toBe([$assigned['id']]);
        $this->postJson('/api/v1/me/inbox/read-all')->assertOk();
        expect($this->getJson('/api/v1/me/inbox/count')->json('unread'))->toBe(0);

        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson("/api/v1/me/inbox/{$assigned['id']}/read")->assertNotFound();
    });

    it('lets me follow and stop following a task I can see', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/follow"))->assertOk();
        $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertJsonPath('data.following', true);
        $this->actingAs(Api::user($this->t['owner']));
        patchTask($this, ['completed' => true]);
        deliver();
        expect(collect(inbox($this, $this->t['member2'])['items'])->pluck('kind')->all())->toBe(['completed']);

        $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}/follow"))->assertOk();
        $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertJsonPath('data.following', false);
    });
});
