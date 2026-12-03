<?php

declare(strict_types=1);

use App\Modules\Api\Application\Actions\DeliverWebhooks;
use App\Modules\Api\Application\Actions\EnqueueWebhooks;
use App\Modules\Api\Application\Actions\ManageWebhookEndpoints;
use App\Modules\Api\Domain\Contracts\DnsResolver;
use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Api\Domain\TransportResult;
use App\Modules\Api\Domain\WebhookSignature;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeSecretSealer;
use Tests\Support\FakeWebhookTransport;

uses(DatabaseTransactions::class);

/*
 * M7.7 (ADR-0021, Figma 167:26626): outgoing webhooks — owners and admins manage endpoints (404 for
 * the rest), the egress rule on save, signed at-least-once delivery from the outbox with the creator's
 * live rights (rule 2), never an import's events (rule 8), retries, rotation, auto-disable.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    app()->instance(SecretSealer::class, $this->sealer = new FakeSecretSealer);
    app()->instance(DnsResolver::class, $this->dns = (new FakeDnsResolver)
        ->set('hooks.example.com', ['93.184.216.34'])
        ->set('other.example.com', ['93.184.216.35'])
        ->set('inside.example.com', ['10.0.0.5'])
        ->set('metadata.example.com', ['169.254.169.254'])
        ->set('six.example.com', ['::1']));
    app()->instance(WebhookTransport::class, $this->wire = new FakeWebhookTransport);
    $this->actingAs(Api::user($this->t['admin']));
});

function whCreate(object $test, array $body = [], ?string $as = null): TestResponse
{
    $test->actingAs(Api::user($test->t[$as ?? 'admin']));

    return $test->postJson(Api::url($test->ws, 'webhooks'), [...['url' => 'https://hooks.example.com/in', 'events' => ['task.created', 'task.updated', 'task.completed', 'task.deleted', 'comment.created', 'project.created', 'project.updated', 'member.joined']], ...$body], Api::key());
}

/**
 * The outbox drain, then the `webhooks` queue: inside the test's transaction the after-commit dispatch
 * never fires, so each due delivery is attempted here — what SendWebhookDelivery does.
 */
function whDrain(object $test): void
{
    app(DrainOutbox::class)->handle(500);
    $due = Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('webhook_deliveries')->whereIn('status', ['pending', 'retrying'])->where('next_attempt_at', '<=', now())->orderBy('id')->get(['id', 'workspace_id']));
    foreach ($due as $d) {
        app(DeliverWebhooks::class)->attempt(trim((string) $d->workspace_id), (string) $d->id);
    }
}

function whRow(object $test, string $id): object
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('webhook_endpoints')->where('id', $id)->first());
}

/** @return list<object> */
function whDeliveries(object $test): array
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('webhook_deliveries')->orderBy('id')->get()->all());
}

describe('managing endpoints — owners and admins only', function () {
    it('creates an endpoint, shows the vtwh_ secret once and stores it only sealed', function () {
        $res = whCreate($this)->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $secret = (string) $res->json('data.secret');
        $id = (string) $res->json('data.id');
        $row = whRow($this, $id);

        expect($secret)->toMatch('/^vtwh_[A-Za-z0-9_-]{43}$/')
            ->and($res->json('data.secret_prefix'))->toBe(substr($secret, 0, 12))
            ->and($res->json('data.status'))->toBe('active')
            ->and($row->secret_sealed)->not->toContain($secret)
            ->and($this->sealer->open((string) $row->secret_sealed, "venttask:webhook:{$this->ws['id']}:{$id}")->reveal())->toBe($secret)
            ->and($row->created_by)->toBe($this->t['admin']);

        $list = $this->getJson(Api::url($this->ws, 'webhooks'))->assertOk();
        expect($list->json('data.endpoints'))->toHaveCount(1)
            ->and(json_encode($list->json()))->not->toContain($secret)
            ->and($list->json('data.endpoints.0.secret_prefix'))->toBe(substr($secret, 0, 12));
    });

    it('answers 404 to members and guests on the page and on every endpoint', function () {
        $id = (string) whCreate($this)->json('data.id');
        foreach (['member', 'guest'] as $role) {
            $this->actingAs(Api::user($this->t[$role]));
            $this->get("/w/{$this->ws['slug']}/settings/webhooks")->assertNotFound();
            $this->getJson(Api::url($this->ws, 'webhooks'))->assertNotFound();
            $this->postJson(Api::url($this->ws, 'webhooks'), ['url' => 'nope'], Api::key())->assertNotFound();
            $this->patchJson(Api::url($this->ws, "webhooks/{$id}"), ['events' => ['task.created']], Api::ifMatch(1))->assertNotFound();
            $this->putJson(Api::url($this->ws, "webhooks/{$id}/active"), ['active' => false])->assertNotFound();
            $this->postJson(Api::url($this->ws, "webhooks/{$id}/rotate"), [], Api::key())->assertNotFound();
            $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"))->assertNotFound();
            $this->getJson(Api::url($this->ws, "webhooks/{$id}/deliveries"))->assertNotFound();
            $this->deleteJson(Api::url($this->ws, "webhooks/{$id}"))->assertNotFound();
        }
        $this->actingAs(Api::user($this->t['owner']));
        $this->get("/w/{$this->ws['slug']}/settings/webhooks")->assertOk();
    });

    it('refuses http, a wrong port, localhost, private, metadata and IPv6-loopback targets with 422 on save', function (string $url) {
        whCreate($this, ['url' => $url])->assertStatus(422)->assertJsonPath('code', 'webhook_url_rejected');
    })->with([
        'http' => 'http://hooks.example.com/in',
        'port' => 'https://hooks.example.com:9443/in',
        'localhost' => 'https://localhost/in',
        '10.x literal' => 'https://10.0.0.5/in',
        'metadata literal' => 'https://169.254.169.254/latest',
        'resolves to 10.x' => 'https://inside.example.com/in',
        'resolves to metadata' => 'https://metadata.example.com/in',
        'resolves to ::1' => 'https://six.example.com/in',
        'does not resolve' => 'https://ghost.example.com/in',
    ]);

    it('needs at least one known event, and a project the admin can see', function () {
        whCreate($this, ['events' => []])->assertStatus(422)->assertJsonValidationErrors('events');
        whCreate($this, ['events' => ['task.exploded']])->assertStatus(422)->assertJsonValidationErrors('events.0');
        whCreate($this, ['project_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA'])->assertStatus(422)->assertJsonValidationErrors('project_id');
    });

    it('edits with If-Match (409 with the current state), and the editing admin becomes its owner', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $id = (string) whCreate($this, [], 'owner')->json('data.id');
        $this->actingAs(Api::user($this->t['admin']));
        $this->patchJson(Api::url($this->ws, "webhooks/{$id}"), ['events' => ['task.created']], Api::ifMatch(7))->assertStatus(409)->assertJsonPath('current.id', $id);
        $this->patchJson(Api::url($this->ws, "webhooks/{$id}"), ['events' => ['task.created'], 'url' => 'https://other.example.com/x'], Api::ifMatch(1))
            ->assertOk()->assertJsonPath('data.events', ['task.created'])->assertJsonPath('data.version', 2);

        expect(whRow($this, $id)->created_by)->toBe($this->t['admin']);
    });

    it('deletes with an Undo that brings it back', function () {
        $id = (string) whCreate($this)->json('data.id');
        $token = $this->deleteJson(Api::url($this->ws, "webhooks/{$id}"))->assertOk()->json('data.undo_token');
        expect($this->getJson(Api::url($this->ws, 'webhooks'))->json('data.endpoints'))->toBe([]);

        $this->postJson("/api/v1/undo/{$token}")->assertSuccessful();
        expect($this->getJson(Api::url($this->ws, 'webhooks'))->json('data.endpoints.0.id'))->toBe($id);
    });

    it('keeps at most 20 endpoints per workspace', function () {
        Api::inScope($this->ws, $this->t['admin'], function () {
            for ($i = 0; $i < 20; $i++) {
                app(ManageWebhookEndpoints::class)->create(app(WorkspaceContext::class), ['url' => 'https://hooks.example.com/'.$i, 'events' => ['task.created'], 'project_id' => null]);
            }
        }, 'admin');
        whCreate($this)->assertStatus(422)->assertJsonPath('code', 'webhook_limit');
    });

    it('over the plan adds or edits nothing but keeps what exists (rule 10)', function () {
        $id = (string) whCreate($this)->json('data.id');
        config(['venttask.default_entitlements' => [...config('venttask.default_entitlements'), 'webhooks.enabled' => false]]);
        whCreate($this)->assertStatus(402)->assertJsonPath('code', 'webhooks_not_in_plan');
        $this->patchJson(Api::url($this->ws, "webhooks/{$id}"), ['events' => ['task.created']], Api::ifMatch(1))->assertStatus(402);
        expect($this->getJson(Api::url($this->ws, 'webhooks'))->assertOk()->json('data.entitled'))->toBeFalse()
            ->and(whRow($this, $id)->deleted_at)->toBeNull();
    });
});

describe('delivery — signed, at least once, with the creator\'s rights', function () {
    it('sends a signed task.created whose signature verifies, with the /v1 task as data', function () {
        $secret = (string) whCreate($this)->json('data.secret');
        $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero copy', 'project_id' => $project['id']], Api::key())->assertCreated()->json('data');
        whDrain($this);

        $sent = collect($this->wire->sent)->first(fn ($r) => $r->headers['X-VentTask-Event'] === 'task.created');
        expect($sent)->not->toBeNull();
        $body = json_decode($sent->body, true);
        expect($sent->url)->toBe('https://hooks.example.com/in')
            ->and($sent->ip)->toBe('93.184.216.34')
            ->and(WebhookSignature::verify($sent->headers['X-VentTask-Signature'], $sent->body, $secret, time()))->toBeTrue()
            ->and($sent->headers['X-VentTask-Delivery'])->toMatch('/^dlv_[0-9A-HJKMNP-TV-Z]{26}$/')
            ->and($body['type'])->toBe('task.created')
            ->and($body['workspace'])->toBe(['id' => $this->ws['id'], 'slug' => $this->ws['slug']])
            ->and($body['data']['id'])->toBe($task['id'])
            ->and($body['data']['title'])->toBe('Hero copy')
            ->and($body['data'])->not->toHaveKeys(['following', 'reminders', 'role']);

        $delivery = collect(whDeliveries($this))->firstWhere('event_type', 'task.created');
        expect($delivery->status)->toBe('succeeded')->and($delivery->attempts)->toBe(1)->and($delivery->response_code)->toBe(200);
    });

    it('queues one event once per endpoint and never sends a delivered one again', function () {
        whCreate($this, ['events' => ['task.created']]);
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine'], Api::key())->assertCreated();
        $outbox = DB::table('outbox')->where('event', 'like', '%TaskChanged')->orderByDesc('id')->first();
        whDrain($this);
        $first = count($this->wire->sent);

        // The outbox delivers at least once: the same event again changes nothing.
        DB::table('processed_events')->where('event_id', $outbox->id)->where('consumer', EnqueueWebhooks::CONSUMER)->delete();
        app(EnqueueWebhooks::class)->task(TaskChanged::fromOutbox($outbox->id, json_decode($outbox->payload, true)), (string) $outbox->id);
        $delivery = whDeliveries($this)[0];
        app(DeliverWebhooks::class)->attempt($this->ws['id'], (string) $delivery->id);

        expect(whDeliveries($this))->toHaveCount(1)->and(count($this->wire->sent))->toBe($first)->and($first)->toBe(1);
    });

    it('never sends a private task the creator cannot see (rule 2)', function () {
        whCreate($this, ['events' => ['task.created']]);
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'My private thing'], Api::key())->assertCreated();
        whDrain($this);

        expect($this->wire->sent)->toBe([])->and(whDeliveries($this))->toBe([]);
    });

    it('sends only the filtered project\'s events', function () {
        $a = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'A'], Api::key())->json('data');
        $b = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'B'], Api::key())->json('data');
        whCreate($this, ['events' => ['task.created'], 'project_id' => $a['id']]);
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'In A', 'project_id' => $a['id']], Api::key());
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'In B', 'project_id' => $b['id']], Api::key());
        whDrain($this);

        expect(array_map(fn ($r) => json_decode($r->body, true)['data']['title'], $this->wire->sent))->toBe(['In A']);
    });

    it('sends nothing an import caused (rule 8), but a project created by hand', function () {
        whCreate($this, ['events' => ['project.created', 'project.updated']]);
        $made = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'By hand'], Api::key())->json('data');
        Api::inScope($this->ws, $this->t['admin'], fn () => app(Outbox::class)->record(new ProjectChanged('created', $this->ws['id'], $made['id'], $this->t['admin'], cause: CausedEvent::IMPORT)));
        whDrain($this);

        expect(array_map(fn ($r) => $r->headers['X-VentTask-Event'], $this->wire->sent))->toBe(['project.created']);
    });

    it('sends comment.created and task.completed and task.deleted with only the id', function () {
        whCreate($this);
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'T'], Api::key())->json('data');
        whDrain($this);
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi']]]]]], Api::key())->assertCreated();
        whDrain($this);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['completed' => true], Api::ifMatch((int) $task['version']))->assertOk();
        whDrain($this);
        $version = Api::inScope($this->ws, $this->t['admin'], fn () => (int) DB::table('tasks')->where('id', $task['id'])->value('version'));
        $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}"), [], Api::ifMatch($version))->assertSuccessful();
        whDrain($this);

        $byType = collect($this->wire->sent)->keyBy(fn ($r) => $r->headers['X-VentTask-Event'])->map(fn ($r) => json_decode($r->body, true)['data']);
        expect($byType->keys()->sort()->values()->all())->toBe(['comment.created', 'task.completed', 'task.created', 'task.deleted'])
            ->and($byType['comment.created']['task_id'])->toBe($task['id'])
            ->and($byType['comment.created']['body']['type'])->toBe('doc')
            ->and($byType['task.completed']['completed'])->toBeTrue()
            ->and($byType['task.deleted'])->toBe(['id' => $task['id']]);
    });

    it('sends member.joined', function () {
        whCreate($this, ['events' => ['member.joined']]);
        event(new MemberJoined($this->ws['id'], $this->t['member2'], 'link'));

        $body = json_decode($this->wire->sent[0]->body, true);
        expect($body['type'])->toBe('member.joined')->and($body['data'])->toMatchArray(['sub' => $this->t['member2'], 'role' => 'member', 'via' => 'link']);
    });

    it('waits while WEBHOOKS_LIVE is off: queued, nothing sent, no attempt counted', function () {
        $this->wire->live = false;
        whCreate($this, ['events' => ['task.created']]);
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Later'], Api::key());
        whDrain($this);
        Artisan::call('webhooks:dispatch');

        $d = whDeliveries($this)[0];
        expect($this->wire->sent)->toBe([])->and($d->status)->toBe('pending')->and($d->attempts)->toBe(0);
    });
});

describe('retries, rotation and switching off', function () {
    it('retries with backoff, gives up after 8 attempts, and switches off after 3 failing days with an Inbox line', function () {
        $this->wire->answer(new TransportResult(500, 811));
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Boom'], Api::key());
        whDrain($this);
        $d = whDeliveries($this)[0];
        expect($d->status)->toBe('retrying')->and($d->attempts)->toBe(1)->and($d->response_code)->toBe(500)->and($d->error_code)->toBe('http_500');
        expect(abs(CarbonImmutable::parse($d->next_attempt_at)->diffInSeconds(now())))->toBeGreaterThanOrEqual(50)->toBeLessThanOrEqual(70);
        expect(whRow($this, $id)->failing_since)->not->toBeNull();

        for ($i = 2; $i <= 8; $i++) {
            Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_deliveries')->where('id', $d->id)->update(['next_attempt_at' => now()->subSecond()]));
            app(DeliverWebhooks::class)->attempt($this->ws['id'], (string) $d->id);
        }
        $d = whDeliveries($this)[0];
        expect($d->status)->toBe('failed')->and($d->attempts)->toBe(8)->and($d->next_attempt_at)->toBeNull()->and(count($this->wire->sent))->toBe(8);

        $this->travel(3)->days();
        $this->travel(1)->minutes();
        Api::inScope($this->ws, $this->t['owner'], fn () => app(DeliverWebhooks::class)->disableIfFailing($id)); // what the nightly sweep does
        whDrain($this);
        $row = whRow($this, $id);
        expect($row->disabled_at)->not->toBeNull()->and($row->disabled_reason)->toBe('failing');
        expect($this->getJson(Api::url($this->ws, 'webhooks'))->json('data.endpoints.0.status'))->toBe('disabled');

        $inbox = $this->getJson('/api/v1/me/inbox')->assertOk()->json('items');
        expect(collect($inbox)->firstWhere('kind', 'webhook_failing'))->toMatchArray(['endpoint' => 'hooks.example.com/in', 'link' => "/w/{$this->ws['slug']}/settings/webhooks"]);
    });

    it('never sends a body built for the previous owner once another admin took the endpoint over (security B1)', function () {
        $this->wire->live = false;
        $this->actingAs(Api::user($this->t['owner']));
        $id = (string) whCreate($this, ['events' => ['task.created']], 'owner')->json('data.id');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Owner only'], Api::key())->assertCreated();
        whDrain($this);
        $queued = whDeliveries($this)[0];
        expect($queued->built_for)->toBe($this->t['owner']);

        $this->actingAs(Api::user($this->t['admin']));
        $this->patchJson(Api::url($this->ws, "webhooks/{$id}"), ['url' => 'https://other.example.com/mine'], Api::ifMatch(1))->assertOk();
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/deliveries/{$queued->id}/retry"))->assertStatus(422)->assertJsonPath('code', 'webhook_owner_changed');
        $this->wire->live = true;
        whDrain($this);

        $d = whDeliveries($this)[0];
        expect($this->wire->sent)->toBe([])
            ->and($d->status)->toBe('failed')
            ->and($d->error_code)->toBe('owner_changed')
            ->and($d->payload)->toBeNull();
    });

    it('re-checks the creator\'s view of the subject before each attempt: a body for a task they can no longer see is dropped, never sent (security S1)', function () {
        $this->wire->live = false;
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        // Owners and admins see every project, so the creator sees a member's task through its project only.
        $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open'], Api::key())->json('data.id');
        $this->actingAs(Api::user($this->t['member']));
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Leaky', 'project_id' => $project], Api::key())->assertCreated()->json('data.id');
        whDrain($this);
        $queued = whDeliveries($this)[0];
        expect($queued->status)->toBe('pending')->and($queued->payload)->not->toBeNull();

        // The task leaves its project while the body waits: it is its author's private task now (rule 2).
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_tasks')->where('task_id', $task)->delete());
        $this->wire->live = true;
        whDrain($this);

        $d = whDeliveries($this)[0];
        expect($this->wire->sent)->toBe([])
            ->and($d->status)->toBe('failed')->and($d->error_code)->toBe('subject_not_visible')->and($d->payload)->toBeNull()->and($d->next_attempt_at)->toBeNull()
            ->and(whRow($this, $id)->disabled_at)->toBeNull();
    });

    it('does not Resend a delivered body whose subject the creator can no longer see: it is emptied and closed (security S1)', function () {
        $this->wire->live = false;
        whCreate($this, ['events' => ['task.created']]);
        // Owners and admins see every project, so the creator sees a member's task through its project only.
        $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open'], Api::key())->json('data.id');
        $this->actingAs(Api::user($this->t['member']));
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Leaky', 'project_id' => $project], Api::key())->assertCreated()->json('data.id');
        whDrain($this);
        $queued = whDeliveries($this)[0];
        Api::inScope($this->ws, $this->t['owner'], function () use ($queued, $task) {
            DB::table('webhook_deliveries')->where('id', $queued->id)->update(['status' => 'succeeded', 'next_attempt_at' => null, 'attempts' => 1]);
            DB::table('project_tasks')->where('task_id', $task)->delete();
        });

        $this->wire->live = true;
        $this->actingAs(Api::user($this->t['admin']));
        $endpoint = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('webhook_endpoints')->value('id'));
        $res = $this->postJson(Api::url($this->ws, "webhooks/{$endpoint}/deliveries/{$queued->id}/retry"))->assertOk();
        whDrain($this);

        $d = whDeliveries($this)[0];
        expect($res->json('data.status'))->toBe('failed')->and($this->wire->sent)->toBe([])
            ->and($d->status)->toBe('failed')->and($d->error_code)->toBe('subject_not_visible')->and($d->payload)->toBeNull();
    });

    it('drops a body that names a project the creator no longer sees even while they still see the task through another one (security S1, partial)', function () {
        $this->wire->live = false;
        whCreate($this, ['events' => ['task.created', 'task.updated']]);
        $open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open A'], Api::key())->json('data.id');
        $hidden = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Hidden B'], Api::key())->json('data.id');
        $this->actingAs(Api::user($this->t['member']));
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Both', 'project_id' => $open], Api::key())->assertCreated()->json('data.id');
        $this->postJson(Api::url($this->ws, "tasks/{$task}/projects"), ['project_id' => $hidden], Api::key())->assertSuccessful();
        whDrain($this);
        $withHidden = collect(whDeliveries($this))->filter(fn ($d) => str_contains((string) $d->payload, 'Hidden B'));
        expect($withHidden)->not->toBeEmpty();

        // B goes out of the creator's sight (deleted here; the task stays visible through A).
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $hidden)->update(['deleted_at' => now()]));
        $this->wire->live = true;
        whDrain($this);

        $rows = collect(whDeliveries($this))->keyBy('id');
        foreach ($withHidden as $d) {
            expect($rows[$d->id]->status)->toBe('failed')->and($rows[$d->id]->error_code)->toBe('subject_not_visible')->and($rows[$d->id]->payload)->toBeNull();
        }
        expect(json_encode($this->wire->sent))->not->toContain('Hidden B');
    });

    it('still sends with the current secret when only the previous one cannot be opened (N2)', function () {
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/rotate"), [], Api::key())->assertSuccessful();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_endpoints')->where('id', $id)->update(['previous_secret_sealed' => base64_encode(random_bytes(64))]));
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'One secret'], Api::key())->assertCreated();
        whDrain($this);

        $d = whDeliveries($this)[0];
        expect($d->status)->toBe('succeeded')->and($d->error_code)->toBeNull()->and($this->wire->sent)->toHaveCount(1)
            ->and(substr_count($this->wire->sent[0]->headers['X-VentTask-Signature'], 'v1='))->toBe(1);
    });

    it('closes a delivery whose secret cannot be opened as secret_unavailable, counts it toward the failing streak and logs ids only (security S2)', function () {
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Sealed away'], Api::key())->assertCreated();
        // The KEK that sealed the secret is gone: every open is refused.
        app()->instance(SecretSealer::class, new FakeSecretSealer);
        app()->forgetInstance(DeliverWebhooks::class);
        Log::spy();
        whDrain($this);

        $d = whDeliveries($this)[0];
        expect($d->status)->toBe('failed')->and($d->error_code)->toBe('secret_unavailable')->and($d->attempts)->toBe(1)->and($d->next_attempt_at)->toBeNull()
            ->and($d->leased_until)->toBeNull()->and($this->wire->sent)->toBe([])
            ->and(whRow($this, $id)->failing_since)->not->toBeNull();
        Log::shouldHaveReceived('error')->withArgs(fn (string $m, array $ctx) => $m === 'webhook_secret_unavailable' && $ctx['endpoint_id'] === $id && $ctx['delivery_id'] === trim((string) $d->id) && ! str_contains(json_encode($ctx), 'vtwh_'))->once();
    });

    it('starts the failing streak again after a quiet day, so one stray error does not switch it off', function () {
        $this->wire->answer(new TransportResult(500, 20));
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_endpoints')->where('id', $id)->update(['failing_since' => now()->subDays(10)]));
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'After the silence'], Api::key());
        whDrain($this);

        $row = whRow($this, $id);
        expect($row->disabled_at)->toBeNull()
            ->and(CarbonImmutable::parse($row->failing_since)->diffInMinutes(now(), true))->toBeLessThan(1);
    });

    it('switches off at the failure that completes 3 days in a row, and tells the creator', function () {
        $this->wire->answer(new TransportResult(503, 20));
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'First'], Api::key());
        whDrain($this);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_endpoints')->where('id', $id)->update(['failing_since' => now()->subDays(3)->subMinute()]));
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Second'], Api::key());
        whDrain($this);
        whDrain($this);

        expect(whRow($this, $id)->disabled_reason)->toBe('failing')
            ->and(collect($this->getJson('/api/v1/me/inbox')->json('items'))->pluck('kind')->all())->toContain('webhook_failing');
    });

    it('re-enables a switched-off endpoint: the streak starts again and waiting deliveries go', function () {
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_endpoints')->where('id', $id)->update(['disabled_at' => now(), 'disabled_reason' => 'failing', 'failing_since' => now()->subDays(4)]));
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Held'], Api::key());
        whDrain($this);
        expect($this->wire->sent)->toBe([]);

        $version = (int) whRow($this, $id)->version;
        $this->putJson(Api::url($this->ws, "webhooks/{$id}/active"), ['active' => true], Api::ifMatch($version))->assertOk()->assertJsonPath('data.status', 'active');
        expect(whRow($this, $id)->failing_since)->toBeNull();
    });

    it('rotates the secret: for 24 hours both signatures go, then only the new one', function () {
        $old = (string) whCreate($this, ['events' => ['task.created']])->json('data.secret');
        $id = (string) $this->getJson(Api::url($this->ws, 'webhooks'))->json('data.endpoints.0.id');
        $new = (string) $this->postJson(Api::url($this->ws, "webhooks/{$id}/rotate"), [], Api::key())->assertOk()->json('data.secret');
        expect($new)->not->toBe($old)->and($this->getJson(Api::url($this->ws, 'webhooks'))->json('data.endpoints.0.previous_secret_until'))->not->toBeNull();

        $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"))->assertStatus(202);
        whDrain($this);
        $header = $this->wire->sent[0]->headers['X-VentTask-Signature'];
        expect(substr_count($header, 'v1='))->toBe(2)
            ->and(WebhookSignature::verify($header, $this->wire->sent[0]->body, $new, time()))->toBeTrue()
            ->and(WebhookSignature::verify($header, $this->wire->sent[0]->body, $old, time()))->toBeTrue();

        $this->travel(25)->hours();
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"))->assertStatus(202);
        whDrain($this);
        $header = $this->wire->sent[1]->headers['X-VentTask-Signature'];
        expect(substr_count($header, 'v1='))->toBe(1)
            ->and(WebhookSignature::verify($header, $this->wire->sent[1]->body, $old, time()))->toBeFalse();
    });

    it('pings through the webhooks queue: queued (202), sent once by the worker, the result in the log', function () {
        $id = (string) whCreate($this)->json('data.id');
        $this->wire->live = false;
        $queued = $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"))->assertStatus(202)->assertJsonPath('data.status', 'pending')->json('data');
        expect($this->wire->sent)->toBe([]); // nothing leaves from the request: only the worker sends

        $this->wire->live = true;
        $this->wire->answer(TransportResult::failed('connection_failed', 30));
        whDrain($this);
        $log = $this->getJson(Api::url($this->ws, "webhooks/{$id}/deliveries"))->assertOk()->json('data.items');
        $ping = collect($log)->firstWhere('id', $queued['id']);
        expect(json_decode($this->wire->sent[0]->body, true)['type'])->toBe('ping')
            ->and($this->wire->sent[0]->headers['X-VentTask-Delivery'])->toBe($queued['delivery_id'])
            ->and($ping)->toMatchArray(['event_type' => 'ping', 'status' => 'failed', 'attempts' => 1, 'error_code' => 'connection_failed'])
            ->and(whRow($this, $id)->failing_since)->toBeNull(); // a ping says nothing about the failing streak

        whDrain($this);
        expect($this->wire->sent)->toHaveCount(1); // tried once, never retried
    });

    it('makes one ping delivery per Idempotency-Key, and one resend per key; without a key it still works', function () {
        $id = (string) whCreate($this)->json('data.id');
        $key = Api::key();
        $first = $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"), [], $key)->assertStatus(202)->json('data');
        $again = $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"), [], $key)->assertStatus(202)->json('data');
        expect($again['id'])->toBe($first['id'])
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_deliveries')->where('event_type', 'ping')->count()))->toBe(1);
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"))->assertStatus(202);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_deliveries')->where('event_type', 'ping')->count()))->toBe(2);
    });

    it('makes one resend per Idempotency-Key', function () {
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Once'], Api::key());
        whDrain($this);
        $delivery = (string) $this->getJson(Api::url($this->ws, "webhooks/{$id}/deliveries"))->json('data.items.0.id');
        $key = Api::key();
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/deliveries/{$delivery}/retry"), [], $key)->assertOk();
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/deliveries/{$delivery}/retry"), [], $key)->assertOk();
        expect($this->wire->sent)->toHaveCount(2); // the original and one resend, not three
    });

    it('pings a switched-off endpoint too', function () {
        $id = (string) whCreate($this)->json('data.id');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_endpoints')->where('id', $id)->update(['disabled_at' => now(), 'disabled_reason' => 'failing']));
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/ping"))->assertStatus(202);
        whDrain($this);

        expect($this->wire->sent)->toHaveCount(1)
            ->and(collect($this->getJson(Api::url($this->ws, "webhooks/{$id}/deliveries"))->json('data.items'))->firstWhere('event_type', 'ping')['status'])->toBe('succeeded');
    });

    it('lists the delivery log and resends a delivered one with the same id and body', function () {
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Log me'], Api::key());
        whDrain($this);
        $log = $this->getJson(Api::url($this->ws, "webhooks/{$id}/deliveries"))->assertOk()->json('data');
        expect($log['items'][0])->toMatchArray(['event_type' => 'task.created', 'status' => 'succeeded', 'attempts' => 1, 'max_attempts' => 8, 'response_code' => 200, 'payload_kept' => true])
            ->and($log['items'][0])->not->toHaveKey('payload');

        $this->postJson(Api::url($this->ws, "webhooks/{$id}/deliveries/{$log['items'][0]['id']}/retry"))->assertOk();
        expect($this->wire->sent)->toHaveCount(2)
            ->and($this->wire->sent[1]->body)->toBe($this->wire->sent[0]->body)
            ->and($this->wire->sent[1]->headers['X-VentTask-Delivery'])->toBe($this->wire->sent[0]->headers['X-VentTask-Delivery']);

        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('webhook_deliveries')->where('id', $log['items'][0]['id'])->update(['payload' => null])); // 7 days on (webhooks:prune)
        $this->postJson(Api::url($this->ws, "webhooks/{$id}/deliveries/{$log['items'][0]['id']}/retry"))->assertStatus(422)->assertJsonPath('code', 'webhook_payload_expired');
    });

    it('switches off when the creator is no longer an admin, and tells the other admins', function () {
        $id = (string) whCreate($this, ['events' => ['task.created']])->json('data.id');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->where('sub', $this->t['admin'])->update(['role' => 'member']));
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'After the demotion'], Api::key());
        whDrain($this);

        expect($this->wire->sent)->toBe([])->and(whRow($this, $id)->disabled_reason)->toBe('creator_lost_access');
        expect(collect($this->getJson('/api/v1/me/inbox')->json('items'))->pluck('kind')->all())->toContain('webhook_orphaned');
    });

    it('goes with the workspace: both tables cascade from it (and the purge sweeps every workspace_id table)', function () {
        $rules = collect(DB::connection('pgsql_owner')->select(
            "select c.conrelid::regclass::text as tbl, c.confdeltype from pg_constraint c
             where c.contype = 'f' and c.confrelid = 'workspaces'::regclass and c.conrelid::regclass::text in ('webhook_endpoints', 'webhook_deliveries')"
        ))->mapWithKeys(fn ($r) => [$r->tbl => $r->confdeltype])->all();

        ksort($rules);

        expect($rules)->toBe(['webhook_deliveries' => 'c', 'webhook_endpoints' => 'c']);
    });
});
