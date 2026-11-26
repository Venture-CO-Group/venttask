<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Realtime\Infrastructure\ResourceChanged;
use App\Modules\Realtime\Providers\RealtimeServiceProvider;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M1.5 (spec 14, ADR-0012): Reverb channels — project.{workspace}.{project} (private and presence)
 * and user.{sub}. A change is broadcast as a thin message (type, id, change, actor): the client
 * reads the resource again through the API, so nothing a person may not see travels on a channel.
 */
beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    // The channels were registered at boot on the "null" broadcaster: register them on Reverb's.
    app(BroadcastManager::class)->forgetDrivers();
    RealtimeServiceProvider::channels();
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'])->assertCreated()->json('data');
});

function joinChannel(object $test, string $channel): TestResponse
{
    return $test->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);
}

describe('channel authorization', function () {
    it('lets me listen to my own user channel only', function () {
        joinChannel($this, "private-user.{$this->t['member']}")->assertOk()->assertJsonStructure(['auth']);
        joinChannel($this, "private-user.{$this->t['owner']}")->assertForbidden();
    });

    it('lets a member who sees the project in, with presence data', function () {
        $channel = "project.{$this->ws['id']}.{$this->project['id']}";
        joinChannel($this, "private-{$channel}")->assertOk();
        $presence = joinChannel($this, "presence-{$channel}")->assertOk()->json('channel_data');
        expect(json_decode((string) $presence, true))->toMatchArray(['user_id' => $this->t['member']])
            ->and(json_decode((string) $presence, true)['user_info'])->toHaveKeys(['sub', 'name']);
    });

    it('keeps out a member who cannot see a private project, and anyone outside the workspace', function () {
        $private = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'])->assertCreated()->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        joinChannel($this, "private-project.{$this->ws['id']}.{$private['id']}")->assertForbidden();

        $stranger = Tenancy::sub();
        Tenancy::profile($stranger);
        Tenancy::workspace('Other', [$stranger => 'owner']);
        $this->actingAs(Api::user($stranger));
        joinChannel($this, "private-project.{$this->ws['id']}.{$this->project['id']}")->assertForbidden();
        joinChannel($this, "presence-project.{$this->ws['id']}.{$this->project['id']}")->assertForbidden();
    });

    it('refuses malformed channel names and guests', function () {
        joinChannel($this, 'private-project.x.y')->assertForbidden();
        joinChannel($this, 'private-project.'.strtolower($this->ws['id']).'.'.strtolower($this->project['id']))->assertForbidden();
        joinChannel($this, "presence-user.{$this->t['member']}")->assertForbidden();
        joinChannel($this, "private-project.{$this->ws['id']}.not-a-ulid")->assertForbidden();
        auth()->logout();
        joinChannel($this, "private-user.{$this->t['member']}")->assertUnauthorized();
    });
});

it('lets in no one who has left the workspace', function () {
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->where('sub', $this->t['member2'])->delete());
    $this->actingAs(Api::user($this->t['member2']));
    joinChannel($this, "private-project.{$this->ws['id']}.{$this->project['id']}")->assertForbidden();
});

describe('broadcasts', function () {
    it('tells the project and the assignee that a task changed — ids only, never its content', function () {
        Event::fake([ResourceChanged::class]);
        $task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), [
            'title' => 'Secret plan', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member2'],
        ])->assertCreated()->json('data');

        Event::assertDispatched(ResourceChanged::class, function (ResourceChanged $event) use ($task) {
            $channels = array_map(fn ($c) => $c->name, $event->broadcastOn());

            return in_array("private-project.{$this->ws['id']}.{$this->project['id']}", $channels, true)
                && in_array("private-user.{$this->t['member2']}", $channels, true)
                && $event->broadcastWith() === ['type' => 'task', 'id' => $task['id'], 'change' => 'created', 'actor' => $this->t['member'], 'workspace_id' => $this->ws['id']]
                && ! str_contains(json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR), 'Secret plan');
        });
    });

    it('tells the project it left when a task is removed from it, and the old assignee', function () {
        $other = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'])->assertCreated()->json('data');
        $task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mover', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member2']])->assertCreated()->json('data');
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "tasks/{$task['id']}/projects"), ['project_id' => $other['id']])->assertSuccessful();

        Event::fake([ResourceChanged::class]);
        $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/projects/{$this->project['id']}"))->assertOk();
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['assignee_sub' => null], Api::ifMatch(1))->assertOk();

        $all = Event::dispatched(ResourceChanged::class)->map(fn ($e) => array_map(fn ($c) => $c->name, $e[0]->broadcastOn()))->flatten()->all();
        expect($all)->toContain("private-project.{$this->ws['id']}.{$this->project['id']}")
            ->toContain("private-project.{$this->ws['id']}.{$other['id']}")
            ->toContain("private-user.{$this->t['member2']}");
    });

    it('tells nobody on their own channel who is no longer in the workspace', function () {
        $task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Left', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member2']])->assertCreated()->json('data');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->where('sub', $this->t['member2'])->delete());
        Event::fake([ResourceChanged::class]);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['title' => 'Left behind'], Api::ifMatch(1))->assertOk();
        Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $e) => ! in_array("private-user.{$this->t['member2']}", array_map(fn ($c) => $c->name, $e->broadcastOn()), true));
    });

    it('tells my other devices when my day changes — plan, remove, order', function () {
        $task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine', 'project_id' => $this->project['id']])->assertCreated()->json('data');
        Event::fake([ResourceChanged::class]);
        $this->putJson(Api::url($this->ws, "tasks/{$task['id']}/my-day"), [])->assertOk();
        $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/my-day"))->assertOk();
        $this->putJson('/api/v1/me/day/order', ['task_ids' => [$task['id']]])->assertOk();

        $mine = Event::dispatched(ResourceChanged::class)->filter(fn ($e) => $e[0]->broadcastWith()['type'] === 'my_day');
        expect($mine)->toHaveCount(3)
            ->and($mine->every(fn ($e) => array_map(fn ($c) => $c->name, $e[0]->broadcastOn()) === ["private-user.{$this->t['member']}"]))->toBeTrue();
    });

    it('tells the project its sections changed', function () {
        Event::fake([ResourceChanged::class]);
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "projects/{$this->project['id']}/sections"), ['name' => 'Doing'])->assertCreated();
        Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $e) => $e->broadcastWith()['type'] === 'project'
            && $e->broadcastWith()['change'] === 'sections'
            && array_map(fn ($c) => $c->name, $e->broadcastOn()) === ["private-project.{$this->ws['id']}.{$this->project['id']}"]);
    });

    it('broadcasts nothing for a change whose transaction was rolled back after it was recorded', function () {
        Event::fake([OutboxRecorded::class]);
        try {
            DB::transaction(function () {
                app(Outbox::class)->record(new TaskChanged('updated', $this->ws['id'], (string) Str::ulid(), $this->t['member']));
                throw new RuntimeException('the action failed after recording');
            });
        } catch (RuntimeException) {
        }
        Event::assertNotDispatched(OutboxRecorded::class);

        DB::transaction(fn () => app(Outbox::class)->record(new TaskChanged('updated', $this->ws['id'], (string) Str::ulid(), $this->t['member'])));
        Event::assertDispatched(OutboxRecorded::class);
    });
});
