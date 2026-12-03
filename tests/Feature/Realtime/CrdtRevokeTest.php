<?php

declare(strict_types=1);

use App\Modules\Realtime\Application\Jobs\RevokeLostCrdtAccess;
use App\Modules\Realtime\Domain\Contracts\PresenceDirectory;
use App\Modules\Realtime\Infrastructure\CrdtSignal;
use App\Modules\Realtime\Infrastructure\NullPresenceDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.11 (ADR-0024 follow-up, ADR-0012 M3.1): whoever loses access to a subject that is edited
 * together hears it at once — `crdt.revoked` with their sub on the subject's channel — so their
 * session closes and the others drop them from the presence row. Ids and numbers only, never text.
 * Access is checked again on the server for every candidate; nobody keeping access is named, and a
 * sub is named only on a channel where that person is present (the others already see them there).
 */
beforeEach(function () {
    config(['venttask.features.crdt' => true]);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
    $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Translate', 'project_id' => $this->project['id']], Api::key())->assertCreated()->json('data');
    $this->base = Api::url($this->ws, "crdt/task_description/{$this->task['id']}");
    // Someone opened the shared description: the subject exists.
    $this->actingAs(Api::user($this->t['member']));
    $this->getJson($this->base)->assertOk();
    $this->actingAs(Api::user($this->t['owner']));
    // Who is on the subject's presence channel (Reverb's HTTP API in production).
    $this->presence = new NullPresenceDirectory;
    $this->presence->present[CrdtSignal::channelName($this->ws['id'], 'task_description', $this->task['id'])] = [$this->t['member'], $this->t['member2'], $this->t['guest']];
    $this->app->instance(PresenceDirectory::class, $this->presence);
});

/** @return list<string> the subs told that their access is gone, for this task's description */
function revokedSubs(object $test): array
{
    $subs = [];
    Event::assertDispatched(CrdtSignal::class, function (CrdtSignal $s) use ($test, &$subs): bool {
        $body = $s->broadcastWith();
        if ($body['type'] === 'crdt.revoked' && $body['id'] === $test->task['id']) {
            expect($body)->toHaveKeys(['subject', 'id', 'seq', 'epoch', 'sub'])
                ->and(array_keys($body))->toBe(['type', 'subject', 'id', 'seq', 'epoch', 'sub'])
                ->and($s->broadcastOn()[0]->name)->toBe("private-crdt.{$test->ws['id']}.task_description.{$test->task['id']}");
            $subs[] = $body['sub'];
        }

        return true;
    });

    return $subs;
}

it('tells a removed member on the subject channel', function () {
    Event::fake([CrdtSignal::class]);
    $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'unassign'])->assertOk();

    expect(revokedSubs($this))->toBe([$this->t['member']]);
});

it('tells a member demoted to guest who no longer sees the project', function () {
    Event::fake([CrdtSignal::class]);
    $this->patchJson(Api::url($this->ws, "members/{$this->t['member']}"), ['role' => 'guest'])->assertOk();

    expect(revokedSubs($this))->toBe([$this->t['member']]);
});

/** @return int how many "who sees it changed: check" signals went out for this task's description (no sub: names nobody) */
function accessChecks(object $test): int
{
    $n = 0;
    Event::assertDispatched(CrdtSignal::class, function (CrdtSignal $s) use ($test, &$n): bool {
        $body = $s->broadcastWith();
        if ($body['type'] === 'crdt.access' && $body['id'] === $test->task['id']) {
            expect($body)->not->toHaveKey('sub');
            $n++;
        }

        return true;
    });

    return $n;
}

it('asks everyone on the channel to check when the project is made private — the one who lost it then gets 404', function () {
    Event::fake([CrdtSignal::class]);
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch((int) $this->project['version']))->assertOk();

    expect(accessChecks($this))->toBe(1);
    $this->actingAs(Api::user($this->t['member']));
    $this->getJson($this->base.'/updates?epoch=1&after=0')->assertNotFound();
});

it('asks everyone to check when the task leaves a project', function () {
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/projects"), ['project_id' => $secret['id']], Api::key())->assertSuccessful();
    Event::fake([CrdtSignal::class]);
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}/projects/{$this->project['id']}"))->assertOk();

    expect(accessChecks($this))->toBe(1);
    $this->actingAs(Api::user($this->t['member']));
    $this->getJson($this->base)->assertNotFound();
});

it('says nothing when nobody loses access', function () {
    Event::fake([CrdtSignal::class]);
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['name' => 'Launch 2'], Api::ifMatch((int) $this->project['version']))->assertOk();
    $this->patchJson(Api::url($this->ws, "members/{$this->t['member']}"), ['role' => 'admin'])->assertOk();

    Event::assertNotDispatched(CrdtSignal::class, fn (CrdtSignal $s): bool => $s->broadcastWith()['type'] === 'crdt.revoked');
});

it('says nothing about a description nobody opened together, nor while the feature is off', function () {
    $other = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Other', 'project_id' => $this->project['id']], Api::key())->json('data');
    config(['venttask.features.crdt' => false]);
    Event::fake([CrdtSignal::class]);
    $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'unassign'])->assertOk();

    Event::assertNotDispatched(CrdtSignal::class);
    expect($other['id'])->not->toBe($this->task['id']);
});

it('keeps the revoked signal after the commit', function () {
    expect((new CrdtSignal('crdt.revoked', $this->ws['id'], 'task_description', $this->task['id'], 0, 1, $this->t['member']))->afterCommit)->toBeTrue();
});

it('names nobody who is not on the channel, and asks everyone to check when presence is not known', function () {
    $this->presence->present = [];
    Event::fake([CrdtSignal::class]);
    $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'unassign'])->assertOk();

    expect(revokedSubs($this))->toBe([])->and(accessChecks($this))->toBe(1);

    $this->presence->present = [CrdtSignal::channelName($this->ws['id'], 'task_description', $this->task['id']) => [$this->t['owner']]];
    Event::fake([CrdtSignal::class]);
    $this->patchJson(Api::url($this->ws, "members/{$this->t['member2']}"), ['role' => 'guest'])->assertOk();
    Event::assertNotDispatched(CrdtSignal::class);
});

it('says nothing on a promotion — a guest made member never hears of descriptions they could not see', function () {
    Event::fake([CrdtSignal::class]);
    $this->patchJson(Api::url($this->ws, "members/{$this->t['guest']}"), ['role' => 'member'])->assertOk();

    Event::assertNotDispatched(CrdtSignal::class);
});

it('reaches a subtask\'s description when its parent leaves the project', function () {
    $sub = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Part', 'parent_id' => $this->task['id']], Api::key())->assertCreated()->json('data');
    $this->actingAs(Api::user($this->t['member']));
    $this->getJson(Api::url($this->ws, "crdt/task_description/{$sub['id']}"))->assertOk();
    $this->actingAs(Api::user($this->t['owner']));
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/projects"), ['project_id' => $secret['id']], Api::key())->assertSuccessful();
    Event::fake([CrdtSignal::class]);
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}/projects/{$this->project['id']}"))->assertOk();

    Event::assertDispatched(CrdtSignal::class, fn (CrdtSignal $s): bool => $s->broadcastWith()['type'] === 'crdt.access' && $s->broadcastWith()['id'] === $sub['id']);
});

it('queues the check only after the commit (the worker must see the new membership)', function () {
    Queue::fake();
    $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'unassign'])->assertOk();

    Queue::assertPushed(RevokeLostCrdtAccess::class, fn (RevokeLostCrdtAccess $job): bool => $job->afterCommit === true && $job->subs === [$this->t['member']] && $job->tries === 1);
});
