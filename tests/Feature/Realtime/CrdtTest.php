<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Realtime\Application\Actions\ForgetErasedCrdtAuthors;
use App\Modules\Realtime\Application\Actions\PruneCrdt;
use App\Modules\Realtime\Application\Queries\CrdtSubjects;
use App\Modules\Realtime\Infrastructure\CrdtSignal;
use App\Modules\Realtime\Providers\RealtimeServiceProvider;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M7.10 (ADR-0024): CRDT infrastructure — Yjs updates appended over REST, a thin Reverb signal
 * (never content), pull, snapshots, a validated Tiptap JSON checkpoint as the canonical state,
 * and an epoch reset when the description changes any other way. The server never reads Yjs.
 */
beforeEach(function () {
    config(['venttask.features.crdt' => true]);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
    $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Translate', 'project_id' => $this->project['id']], Api::key())->assertCreated()->json('data');
    $this->base = Api::url($this->ws, "crdt/task_description/{$this->task['id']}");
});

function crdtWords(string $text): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
}

function crdtAppend(object $test, string $bytes = "\x01\x02\x03", int $epoch = 1, ?string $id = null): TestResponse
{
    return $test->postJson($test->base.'/updates', ['epoch' => $epoch, 'client_update_id' => $id ?? (string) Str::uuid(), 'update' => base64_encode($bytes)]);
}

describe('append and pull', function () {
    it('appends an update with a monotonic seq and hands it back on pull', function () {
        crdtAppend($this, "\x00\xffone")->assertCreated()->assertJsonPath('data.seq', 1)->assertJsonPath('data.epoch', 1);
        crdtAppend($this, "\x00\xfftwo")->assertCreated()->assertJsonPath('data.seq', 2);

        $pulled = $this->getJson($this->base.'/updates?epoch=1&after=1')->assertOk()->json('data');
        expect($pulled['seq'])->toBe(2)
            ->and($pulled['updates'])->toHaveCount(1)
            ->and(base64_decode($pulled['updates'][0]['update']))->toBe("\x00\xfftwo");
    });

    it('is idempotent on client_update_id: the same update twice keeps one row and one seq', function () {
        $id = (string) Str::uuid();
        crdtAppend($this, 'abc', 1, $id)->assertCreated()->assertJsonPath('data.seq', 1);
        crdtAppend($this, 'abc', 1, $id)->assertOk()->assertJsonPath('data.seq', 1);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('crdt_updates')->count()))->toBe(1);
    });

    it('gives the whole state: epoch, updates, can_edit and the canonical description', function () {
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => crdtWords('Start')], Api::ifMatchDescription(1, 1))->assertOk();
        $state = $this->getJson($this->base)->assertOk()->json('data');
        expect($state)->toMatchArray(['subject' => 'task_description', 'id' => $this->task['id'], 'epoch' => 1, 'seq' => 0, 'can_edit' => true, 'snapshot' => null, 'updates' => []])
            ->and($state['canonical']['description'])->toEqual(crdtWords('Start'))
            ->and($state['canonical']['version'])->toBe(2)
            ->and($state['canonical']['description_version'])->toBe(2);
    });

    it('refuses an update from another epoch with 409 and the current epoch', function () {
        crdtAppend($this, 'x', 7)->assertStatus(409)->assertJsonPath('code', 'crdt_epoch_changed')->assertJsonPath('epoch', 1);
        $this->getJson($this->base.'/updates?epoch=7&after=0')->assertStatus(409)->assertJsonPath('code', 'crdt_epoch_changed');
    });

    it('refuses an update over 64 KB, an empty one and one that is not base64', function () {
        crdtAppend($this, str_repeat('a', 65537))->assertStatus(413)->assertJsonPath('code', 'crdt_update_too_large');
        crdtAppend($this, str_repeat('a', 65536))->assertCreated();
        $this->postJson($this->base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => ''])->assertUnprocessable();
        $this->postJson($this->base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => '***'])->assertUnprocessable();
        $this->postJson($this->base.'/updates', ['epoch' => 1, 'client_update_id' => 'not-a-uuid', 'update' => 'AA=='])->assertUnprocessable();
    });

    it('rate-limits updates per member', function () {
        config(['venttask.crdt.updates_per_minute' => 3]);
        RateLimiter::clear('crdt:update:'.$this->t['member']);
        foreach (range(1, 3) as $i) {
            crdtAppend($this, "u{$i}")->assertCreated();
        }
        crdtAppend($this, 'u4')->assertStatus(429)->assertJsonPath('code', 'crdt_rate_limited')->assertHeader('Retry-After');
        RateLimiter::clear('crdt:update:'.$this->t['member']);
    });

    it('signals the subject channel with ids and seq only — never the update', function () {
        Event::fake([CrdtSignal::class]);
        crdtAppend($this, 'Secret words')->assertCreated();
        Event::assertDispatched(CrdtSignal::class, function (CrdtSignal $signal): bool {
            $wire = json_encode($signal->broadcastWith(), JSON_THROW_ON_ERROR);

            return array_map(fn ($c) => $c->name, $signal->broadcastOn()) === ["private-crdt.{$this->ws['id']}.task_description.{$this->task['id']}"]
                && $signal->broadcastWith() === ['type' => 'crdt', 'subject' => 'task_description', 'id' => $this->task['id'], 'seq' => 1, 'epoch' => 1]
                && ! str_contains($wire, base64_encode('Secret words'));
        });
    });

    it('is 404 while the feature is off', function () {
        config(['venttask.features.crdt' => false]);
        $this->getJson($this->base)->assertNotFound();
        crdtAppend($this)->assertNotFound();
    });
});

describe('permissions', function () {
    it('lets a viewer read and follow but not write; a commenter neither writes', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inside', 'project_id' => $private['id']], Api::key())->json('data');
        $base = Api::url($this->ws, "crdt/task_description/{$task['id']}");
        $this->postJson($base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => 'AQ=='])->assertCreated();

        foreach (['viewer', 'commenter'] as $role) {
            $sub = $this->t['member2'];
            Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $private['id'])->where('sub', $sub)->delete());
            Api::addToProject($this->ws, $this->t['owner'], $private['id'], $sub, $role);
            $this->actingAs(Api::user($sub));
            $this->getJson($base)->assertOk()->assertJsonPath('data.can_edit', false);
            $this->getJson($base.'/updates?epoch=1&after=0')->assertOk()->assertJsonCount(1, 'data.updates');
            $this->postJson($base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => 'AQ=='])->assertForbidden();
            $this->postJson($base.'/snapshots', ['epoch' => 1, 'upto_seq' => 1, 'state' => 'AQ=='])->assertForbidden();
            $this->postJson($base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('x')])->assertForbidden();
        }
    });

    it('answers 404 to someone who cannot see the task, to a guest and to another workspace', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inside', 'project_id' => $private['id']], Api::key())->json('data');
        $base = Api::url($this->ws, "crdt/task_description/{$task['id']}");
        foreach (['member2', 'guest'] as $who) {
            $this->actingAs(Api::user($this->t[$who]));
            $this->getJson($base)->assertNotFound();
            $this->getJson($base.'/updates?epoch=1&after=0')->assertNotFound();
            $this->postJson($base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => 'AQ=='])->assertNotFound();
            $this->postJson($base.'/checkpoint', ['epoch' => 1, 'seq' => 0, 'description' => crdtWords('x')])->assertNotFound();
        }
        $other = Api::team('Beta');
        $this->actingAs(Api::user($other['owner']));
        $this->getJson(Api::url($other['ws'], "crdt/task_description/{$this->task['id']}"))->assertNotFound();
        $this->getJson($this->base)->assertNotFound();
    });

    it('closes the door once access is lost: the next update and pull are 404', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inside', 'project_id' => $private['id']], Api::key())->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $private['id'], $this->t['member2'], 'editor');
        $base = Api::url($this->ws, "crdt/task_description/{$task['id']}");
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson($base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => 'AQ=='])->assertCreated();

        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $private['id'])->where('sub', $this->t['member2'])->delete());
        $this->postJson($base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => 'AQ=='])->assertNotFound();
        $this->getJson($base.'/updates?epoch=1&after=0')->assertNotFound();
    });

    it('knows the doc subject: a project viewer reads, an editor writes, an outsider gets nothing', function () {
        $doc = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Plan'], Api::key())->assertCreated()->json('data.id');
        $access = fn (string $sub) => Api::inScope($this->ws, $sub, fn () => app(CrdtSubjects::class)->access(
            WorkspaceContext::scoped($sub, $this->ws['id'], 'member'), 'doc', $doc,
        ), 'member');
        expect($access($this->t['member']))->toBe(['read' => true, 'write' => true]);
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, "projects/{$private['id']}/docs"), ['title' => 'Hidden'], Api::key())->json('data.id');
        Api::addToProject($this->ws, $this->t['owner'], $private['id'], $this->t['member2'], 'viewer');
        $as = fn (string $sub, string $id) => Api::inScope($this->ws, $sub, fn () => app(CrdtSubjects::class)->access(
            WorkspaceContext::scoped($sub, $this->ws['id'], 'member'), 'doc', $id,
        ), 'member');
        expect($as($this->t['member2'], $hidden))->toBe(['read' => true, 'write' => false])
            ->and($as($this->t['guest'], $hidden))->toBeNull()
            ->and($as($this->t['member'], (string) Str::ulid()))->toBeNull();
    });
});

describe('checkpoint (the canonical state)', function () {
    it('writes the validated Tiptap JSON into the description, with a new version', function () {
        crdtAppend($this)->assertCreated();
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('Merged text')])
            ->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.description_version', 2)->assertJsonPath('data.checkpoint_seq', 1);
        $task = $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertOk()->json('data');
        expect($task['description'])->toEqual(crdtWords('Merged text'))->and($task['version'])->toBe(1)->and($task['description_version'])->toBe(2);
        // Still the same epoch: the checkpoint is not a "write from elsewhere".
        $this->getJson($this->base)->assertJsonPath('data.epoch', 1);
    });

    it('refuses a node off the allowlist (and raw HTML) with 422 and leaves the canonical as it was', function () {
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => crdtWords('Kept')], Api::ifMatchDescription(1, 1))->assertOk();
        crdtAppend($this)->assertCreated();
        foreach ([
            ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => 'https://evil.example/x.png']]]],
            ['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'H']]]]],
            ['type' => 'doc', 'content' => [['type' => 'html', 'content' => '<script>alert(1)</script>']]],
        ] as $bad) {
            $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => $bad])->assertUnprocessable()->assertJsonValidationErrors('description');
        }
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->json('data.description'))->toEqual(crdtWords('Kept'));
    });

    it('refuses an older seq, a seq it never handed out, and another epoch', function () {
        crdtAppend($this)->assertCreated();
        crdtAppend($this)->assertCreated();
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 2, 'description' => crdtWords('Two')])->assertOk();
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('One')])->assertStatus(409)->assertJsonPath('code', 'crdt_stale_checkpoint');
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 9, 'description' => crdtWords('Nine')])->assertUnprocessable()->assertJsonPath('code', 'crdt_unknown_seq');
        $this->postJson($this->base.'/checkpoint', ['epoch' => 2, 'seq' => 2, 'description' => crdtWords('Two')])->assertStatus(409)->assertJsonPath('code', 'crdt_epoch_changed');
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->json('data.description'))->toEqual(crdtWords('Two'));
    });
});

describe('the description\'s own version (owner decision 2026-12-02)', function () {
    it('moves only description_version on a checkpoint: another field\'s If-Match stays valid while someone types', function () {
        crdtAppend($this);
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('Typed together')])->assertOk();
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['title' => 'Renamed while typing'], Api::ifMatch(1))
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.description_version', 2);
        // The same text checkpointed again moves nothing.
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('Typed together')])->assertOk()->assertJsonPath('data.description_version', 2);
    });

    it('keeps an old /v1 client working: a description PATCH with If-Match only goes through, moves both versions, resets the epoch', function () {
        $url = Api::url($this->ws, "tasks/{$this->task['id']}");
        crdtAppend($this);
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('Checkpointed')])->assertOk();
        $this->patchJson($url, ['description' => crdtWords('Old client')], Api::ifMatch(1))
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.description_version', 3);
        expect($this->getJson($url)->json('data.description'))->toEqual(crdtWords('Old client'));
        $this->getJson($this->base)->assertJsonPath('data.epoch', 2);
        // If-Match itself still applies as before.
        $this->patchJson($url, ['description' => crdtWords('Stale')], Api::ifMatch(1))->assertStatus(409)->assertJsonPath('code', 'version_conflict');
        // A malformed If-Match-Description is refused like a missing If-Match.
        $this->patchJson($url, ['description' => crdtWords('Bad header')], ['If-Match' => '"2"', 'If-Match-Description' => 'nope'])->assertStatus(428);
    });

    it('refuses a stale If-Match-Description (409) when it is sent', function () {
        $url = Api::url($this->ws, "tasks/{$this->task['id']}");
        crdtAppend($this);
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('Checkpointed')])->assertOk();
        // The task's version is still 1, but the description moved on: the stale edit is refused, nothing changes.
        $this->patchJson($url, ['description' => crdtWords('Stale overwrite')], Api::ifMatchDescription(1, 1))
            ->assertStatus(409)->assertJsonPath('code', 'version_conflict')->assertJsonPath('current.description_version', 2);
        expect($this->getJson($url)->json('data.description'))->toEqual(crdtWords('Checkpointed'));
        // With both versions current it goes through, moves both, and starts a new CRDT epoch.
        $this->patchJson($url, ['description' => crdtWords('Fresh')], Api::ifMatchDescription(1, 2))
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.description_version', 3);
        $this->getJson($this->base)->assertJsonPath('data.epoch', 2);
    });

    it('moves description_version on any other write of the description (trigger), not on other fields', function () {
        $read = fn () => Api::inScope($this->ws, $this->t['owner'], fn () => (int) DB::table('tasks')->where('id', $this->task['id'])->value('description_version'));
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $this->task['id'])->update(['description' => json_encode(crdtWords('Imported'))]));
        expect($read())->toBe(2);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $this->task['id'])->update(['title' => 'Only the title']));
        expect($read())->toBe(2);
    });
});

describe('epoch reset', function () {
    it('starts a new epoch when the description changes another way, signals crdt.reset, refuses the old epoch', function () {
        crdtAppend($this)->assertCreated();
        Event::fake([CrdtSignal::class]);
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => crdtWords('From the API')], Api::ifMatchDescription(1, 1))->assertOk();

        Event::assertDispatched(CrdtSignal::class, fn (CrdtSignal $s): bool => $s->broadcastWith() === ['type' => 'crdt.reset', 'subject' => 'task_description', 'id' => $this->task['id'], 'seq' => 1, 'epoch' => 2]);
        crdtAppend($this, 'late', 1)->assertStatus(409)->assertJsonPath('epoch', 2);
        $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('Stale')])->assertStatus(409);
        $state = $this->getJson($this->base)->assertOk()->json('data');
        expect($state['epoch'])->toBe(2)->and($state['updates'])->toBe([])
            ->and($state['canonical']['description'])->toEqual(crdtWords('From the API'));
        crdtAppend($this, 'fresh', 2)->assertCreated()->assertJsonPath('data.seq', 2);
    });

    it('notices a write that sent no event (import, automation) on the next request', function () {
        crdtAppend($this)->assertCreated();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $this->task['id'])->update(['description' => json_encode(crdtWords('Imported'))]));
        crdtAppend($this, 'late', 1)->assertStatus(409)->assertJsonPath('code', 'crdt_epoch_changed')->assertJsonPath('epoch', 2);
    });

    it('does not reset on other field changes', function () {
        crdtAppend($this)->assertCreated();
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['title' => 'Renamed'], Api::ifMatch(1))->assertOk();
        crdtAppend($this, 'more', 1)->assertCreated();
    });
});

describe('review hardening', function () {
    it('lets an editor ask for a new epoch when the shared state cannot be loaded — once per epoch', function () {
        crdtAppend($this, 'garbage');
        Event::fake([CrdtSignal::class]);
        $this->postJson($this->base.'/reset', ['epoch' => 1])->assertOk()->assertJsonPath('data.epoch', 2);
        Event::assertDispatched(CrdtSignal::class, fn (CrdtSignal $s): bool => $s->broadcastWith()['type'] === 'crdt.reset' && $s->broadcastWith()['epoch'] === 2);
        // A second client of the same broken epoch does not restart the new one.
        $this->postJson($this->base.'/reset', ['epoch' => 1])->assertOk()->assertJsonPath('data.epoch', 2);
        expect($this->getJson($this->base)->json('data.updates'))->toBe([]);

        $this->actingAs(Api::user($this->t['guest']));
        $this->postJson($this->base.'/reset', ['epoch' => 2])->assertNotFound();
    });

    it('refuses a reset from a reader and rate-limits it', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inside', 'project_id' => $private['id']], Api::key())->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $private['id'], $this->t['member2'], 'viewer');
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "crdt/task_description/{$task['id']}/reset"), ['epoch' => 1])->assertForbidden();

        $this->actingAs(Api::user($this->t['member']));
        config(['venttask.crdt.resets_per_minute' => 1]);
        RateLimiter::clear('crdt:reset:'.$this->t['member']);
        $this->postJson($this->base.'/reset', ['epoch' => 1])->assertOk();
        $this->postJson($this->base.'/reset', ['epoch' => 2])->assertStatus(429);
        RateLimiter::clear('crdt:reset:'.$this->t['member']);
    });

    it('takes a seed only into an empty epoch (if_empty): the second opener reloads', function () {
        $seed = fn (string $b) => $this->postJson($this->base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => base64_encode($b), 'if_empty' => true]);
        $seed('first seed')->assertCreated();
        $seed('second seed')->assertStatus(409)->assertJsonPath('code', 'crdt_not_empty');
        expect($this->getJson($this->base)->json('data.updates'))->toHaveCount(1);
    });

    it('takes a seed as large as a snapshot (the whole canonical text in one update), only into an empty epoch', function () {
        $big = str_repeat('s', 200_000);
        $this->postJson($this->base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => base64_encode($big)])->assertStatus(413);
        $this->postJson($this->base.'/updates', ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => base64_encode($big), 'if_empty' => true])->assertCreated();
    });

    it('sends its signals only after the commit', function () {
        expect((new CrdtSignal('crdt', $this->ws['id'], 'task_description', $this->task['id'], 1, 1))->afterCommit)->toBeTrue();
    });

    it('drops the old epoch\'s log as soon as a new epoch begins', function () {
        crdtAppend($this, 'old');
        $this->postJson($this->base.'/reset', ['epoch' => 1])->assertOk();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('crdt_updates')->count()))->toBe(0);
    });

    it('answers a retry kept in a dead epoch with the epoch change, not a stale success', function () {
        $id = (string) Str::uuid();
        crdtAppend($this, 'x', 1, $id)->assertCreated();
        $this->postJson($this->base.'/reset', ['epoch' => 1])->assertOk();
        crdtAppend($this, 'x', 1, $id)->assertStatus(409)->assertJsonPath('epoch', 2);
    });

    it('restarts the log from the canonical text past the byte budget since the last snapshot', function () {
        config(['venttask.crdt.max_bytes_since_snapshot' => 100]);
        crdtAppend($this, str_repeat('a', 60))->assertCreated();
        crdtAppend($this, str_repeat('b', 60))->assertStatus(409)->assertJsonPath('code', 'crdt_epoch_changed')->assertJsonPath('epoch', 2);
        crdtAppend($this, str_repeat('c', 60), 2)->assertCreated();
    });

    it('rate-limits the bytes a member sends', function () {
        config(['venttask.crdt.bytes_per_minute' => 100]);
        RateLimiter::clear('crdt:bytes:'.$this->t['member']);
        crdtAppend($this, str_repeat('a', 60))->assertCreated();
        crdtAppend($this, str_repeat('b', 60))->assertStatus(429)->assertJsonPath('code', 'crdt_rate_limited');
        RateLimiter::clear('crdt:bytes:'.$this->t['member']);
    });

    it('answers a pull with at most pull_bytes (always one update), the rest with more = true', function () {
        config(['venttask.crdt.pull_bytes' => 100]);
        foreach (['a', 'b', 'c'] as $c) {
            crdtAppend($this, str_repeat($c, 60))->assertCreated();
        }
        $first = $this->getJson($this->base.'/updates?epoch=1&after=0')->json('data');
        expect(array_column($first['updates'], 'seq'))->toBe([1])->and($first['more'])->toBeTrue();
        $next = $this->getJson($this->base.'/updates?epoch=1&after=1')->json('data');
        expect(array_column($next['updates'], 'seq'))->toBe([2])->and($next['more'])->toBeTrue();
    });

    it('takes a snapshot only when it asked for one, and keeps only the latest', function () {
        config(['venttask.crdt.snapshot_every' => 2]);
        crdtAppend($this);
        $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 1, 'state' => 'AQ=='])->assertStatus(409)->assertJsonPath('code', 'crdt_snapshot_not_due');
        crdtAppend($this);
        $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 2, 'state' => 'AQ=='])->assertCreated();
        crdtAppend($this);
        crdtAppend($this);
        $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 4, 'state' => 'Ag=='])->assertCreated();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('crdt_snapshots')->pluck('upto_seq')->map(fn ($v) => (int) $v)->all()))->toBe([4]);
    });

    it('drops the log of a text changed another way at night — no erased name stays in it (spec 18)', function () {
        crdtAppend($this, 'Mentions @Erased Person');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $this->task['id'])->update(['description' => json_encode(crdtWords('Deleted user'))]));
        app(PruneCrdt::class)->workspace($this->ws['id']);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => [DB::table('crdt_updates')->count(), DB::table('crdt_subjects')->value('epoch')]))->toBe([0, 2]);
    });

    it('restarts an idle epoch older than 30 days at night', function () {
        crdtAppend($this);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('crdt_updates')->update(['created_at' => now()->subDays(31)]));
        app(PruneCrdt::class)->workspace($this->ws['id']);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => [DB::table('crdt_updates')->count(), DB::table('crdt_subjects')->value('epoch')]))->toBe([0, 2]);
    });
});

describe('snapshots and retention', function () {
    it('asks for a snapshot past the threshold, keeps it, and serves it to a late joiner', function () {
        config(['venttask.crdt.snapshot_every' => 3]);
        crdtAppend($this)->assertJsonPath('data.snapshot_due', false);
        crdtAppend($this);
        crdtAppend($this)->assertJsonPath('data.snapshot_due', true);
        $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 3, 'state' => base64_encode("\x00state")])->assertCreated();
        crdtAppend($this, 'after')->assertJsonPath('data.snapshot_due', false);

        $state = $this->getJson($this->base)->json('data');
        expect($state['snapshot']['upto_seq'])->toBe(3)
            ->and(base64_decode($state['snapshot']['state']))->toBe("\x00state")
            ->and(array_column($state['updates'], 'seq'))->toBe([4]);
        // A puller that is behind the snapshot gets the snapshot too.
        $pulled = $this->getJson($this->base.'/updates?epoch=1&after=1')->json('data');
        expect($pulled['snapshot']['upto_seq'])->toBe(3)->and(array_column($pulled['updates'], 'seq'))->toBe([4]);
        expect($this->getJson($this->base.'/updates?epoch=1&after=3')->json('data.snapshot'))->toBeNull();
    });

    it('refuses a snapshot over 1 MB, ahead of the log, or of another epoch', function () {
        crdtAppend($this);
        $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 1, 'state' => base64_encode(str_repeat('s', 1048577))])->assertStatus(413)->assertJsonPath('code', 'crdt_snapshot_too_large');
        $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 5, 'state' => 'AQ=='])->assertUnprocessable()->assertJsonPath('code', 'crdt_unknown_seq');
        $this->postJson($this->base.'/snapshots', ['epoch' => 3, 'upto_seq' => 1, 'state' => 'AQ=='])->assertStatus(409);
    });

    it('prunes the updates a snapshot covers after 7 days, the dead epochs, and the subjects of purged tasks', function () {
        config(['venttask.crdt.snapshot_every' => 2]);
        crdtAppend($this);
        crdtAppend($this);
        $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 2, 'state' => 'AQ=='])->assertCreated();
        crdtAppend($this);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('crdt_updates')->update(['created_at' => now()->subDays(8)]));

        // The command finds the workspaces on the owner connection (committed rows); here the action runs on the test's own.
        $this->artisan('crdt:prune')->assertSuccessful();
        app(PruneCrdt::class)->workspace($this->ws['id']);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('crdt_updates')->orderBy('seq')->pluck('seq')->all()))->toBe([3]);

        // A task purged from the trash (its id no longer exists) takes its CRDT rows with it.
        $ghost = (string) Str::ulid();
        Api::inScope($this->ws, $this->t['owner'], function () use ($ghost) {
            DB::table('crdt_subjects')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'subject_type' => 'task_description', 'subject_id' => $ghost, 'created_at' => now(), 'updated_at' => now()]);
            DB::insert("insert into crdt_updates (id, workspace_id, subject_type, subject_id, epoch, seq, update, client_update_id, created_at) values (?, ?, 'task_description', ?, 1, 1, decode('AQ==', 'base64'), ?, now())", [(string) Str::ulid(), $this->ws['id'], $ghost, (string) Str::uuid()]);
        });
        app(PruneCrdt::class)->workspace($this->ws['id']);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => [
            DB::table('crdt_subjects')->where('subject_id', $ghost)->count(),
            DB::table('crdt_updates')->where('subject_id', $ghost)->count(),
            DB::table('crdt_subjects')->where('subject_id', $this->task['id'])->count(),
        ]))->toBe([0, 0, 1]);
    });
});

it('forgets the author of updates, snapshots and checkpoints of an erased account', function () {
    config(['venttask.crdt.snapshot_every' => 1]);
    crdtAppend($this);
    $this->postJson($this->base.'/snapshots', ['epoch' => 1, 'upto_seq' => 1, 'state' => 'AQ=='])->assertCreated();
    $this->postJson($this->base.'/checkpoint', ['epoch' => 1, 'seq' => 1, 'description' => crdtWords('Mine')])->assertOk();

    // The listener works on the owner connection across workspaces; here it shares the test's
    // connection (and transaction), inside the workspace's scope, so it sees the rows written above.
    DB::purge('pgsql_owner');
    app('db')->extend('pgsql_owner', fn () => DB::connection('pgsql'));
    Api::inScope($this->ws, $this->t['owner'], fn () => app(ForgetErasedCrdtAuthors::class)->handle(new AccountErased($this->t['member'], null, null)));
    DB::purge('pgsql_owner');
    expect(collect(Event::getRawListeners()[AccountErased::class] ?? [])->contains(fn ($l) => $l === [ForgetErasedCrdtAuthors::class, 'handle']))->toBeTrue();

    $left = Api::inScope($this->ws, $this->t['owner'], fn () => [
        DB::table('crdt_updates')->whereNotNull('author_sub')->count(),
        DB::table('crdt_snapshots')->whereNotNull('author_sub')->count(),
        DB::table('crdt_subjects')->whereNotNull('checkpoint_by')->count(),
    ]);
    expect($left)->toBe([0, 0, 0]);
});

it('keeps each workspace\'s CRDT rows to itself under RLS (raw SQL)', function () {
    crdtAppend($this);
    $other = Api::team('Beta');
    $seen = Api::inScope($other['ws'], $other['owner'], fn () => [
        DB::selectOne('select count(*) as c from crdt_updates')->c,
        DB::selectOne('select count(*) as c from crdt_subjects')->c,
    ]);
    expect($seen)->toBe([0, 0]);
    expect(fn () => Api::inScope($other['ws'], $other['owner'], fn () => DB::insert(
        "insert into crdt_subjects (id, workspace_id, subject_type, subject_id, created_at, updated_at) values (?, ?, 'task_description', ?, now(), now())",
        [(string) Str::ulid(), $this->ws['id'], (string) Str::ulid()],
    )))->toThrow(Exception::class);
});

describe('channel', function () {
    beforeEach(function () {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        app(BroadcastManager::class)->forgetDrivers();
        RealtimeServiceProvider::channels();
        $this->channel = "crdt.{$this->ws['id']}.task_description.{$this->task['id']}";
    });

    $join = fn (object $test, string $name) => $test->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $name]);

    it('lets in whoever sees the task; presence hands out sub and name from the server', function () use ($join) {
        $join($this, "private-{$this->channel}")->assertOk();
        $data = json_decode((string) $join($this, "presence-{$this->channel}")->assertOk()->json('channel_data'), true);
        expect($data['user_id'])->toBe($this->t['member'])->and(array_keys($data['user_info']))->toBe(['sub', 'name']);
    });

    it('keeps out another workspace, someone who cannot see the task, unknown subjects and malformed names', function () use ($join) {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inside', 'project_id' => $private['id']], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $join($this, "private-crdt.{$this->ws['id']}.task_description.{$hidden['id']}")->assertForbidden();
        $join($this, "private-crdt.{$this->ws['id']}.secrets.{$this->task['id']}")->assertForbidden();
        $join($this, "private-crdt.{$this->ws['id']}.task_description.not-a-ulid")->assertForbidden();
        $join($this, 'private-crdt.'.strtolower($this->ws['id']).".task_description.{$this->task['id']}")->assertForbidden();

        $stranger = Tenancy::sub();
        Tenancy::profile($stranger);
        Tenancy::workspace('Other', [$stranger => 'owner']);
        $this->actingAs(Api::user($stranger));
        $join($this, "private-{$this->channel}")->assertForbidden();
        $join($this, "presence-{$this->channel}")->assertForbidden();
    });

    it('is closed while the feature is off', function () use ($join) {
        config(['venttask.features.crdt' => false]);
        $join($this, "private-{$this->channel}")->assertForbidden();
    });
});
