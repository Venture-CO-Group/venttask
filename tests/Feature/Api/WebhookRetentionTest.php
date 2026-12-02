<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Api\Application\Actions\ManageWebhookEndpoints;
use App\Modules\Api\Domain\Contracts\DnsResolver;
use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeSecretSealer;
use Tests\Support\FakeWebhookTransport;

/*
 * M7.7 (ADR-0021): what runs on the owner connection across workspaces — webhooks:prune (payloads 7
 * days, log rows 30, deleted endpoints a day, the failing and orphaned sweeps), webhooks:dispatch, and
 * the erasure (spec 18). Like AccountErasureTest these rows are committed, so the test cleans up.
 */
beforeEach(function () {
    app()->instance(SecretSealer::class, new FakeSecretSealer);
    app()->instance(DnsResolver::class, (new FakeDnsResolver)->set('hooks.example.com', ['93.184.216.34']));
    app()->instance(WebhookTransport::class, $this->wire = new FakeWebhookTransport);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->owner = DB::connection('pgsql_owner');
});

afterEach(function () {
    $this->owner->table('webhook_endpoints')->where('workspace_id', $this->ws['id'])->delete();
    $this->owner->table('notifications')->where('workspace_id', $this->ws['id'])->delete();
});

function whMake(object $test, string $as = 'admin'): string
{
    return (string) Api::inScope($test->ws, $test->t[$as], fn () => app(ManageWebhookEndpoints::class)->create(app(WorkspaceContext::class), ['url' => 'https://hooks.example.com/in', 'events' => ['task.created'], 'project_id' => null]), $as)['endpoint']['id'];
}

function whDelivery(object $test, string $endpoint, array $row): string
{
    $id = (string) Str::ulid();
    $test->owner->table('webhook_deliveries')->insert([
        'id' => $id, 'workspace_id' => $test->ws['id'], 'endpoint_id' => $endpoint, 'event_id' => (string) Str::ulid(), 'event_type' => 'task.created',
        'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'payload' => '{"a":1}', 'built_for' => $test->t['admin'], 'created_at' => now(), 'updated_at' => now(), ...$row,
    ]);

    return $id;
}

it('drops payloads after 7 days, log rows after 30, deleted endpoints after a day', function () {
    $live = whMake($this);
    $gone = whMake($this);
    $fresh = whDelivery($this, $live, ['status' => 'succeeded', 'next_attempt_at' => null]);
    $week = whDelivery($this, $live, ['status' => 'retrying', 'created_at' => now()->subDays(8)]);
    $month = whDelivery($this, $live, ['status' => 'succeeded', 'next_attempt_at' => null, 'created_at' => now()->subDays(31)]);
    $this->owner->table('webhook_endpoints')->where('id', $gone)->update(['deleted_at' => now()->subDays(2)]);

    Artisan::call('webhooks:prune');

    $rows = $this->owner->table('webhook_deliveries')->whereIn('id', [$fresh, $week, $month])->get()->keyBy(fn ($r) => (string) $r->id);
    expect($rows[$fresh]->payload)->toBe('{"a":1}')
        ->and($rows[$week]->payload)->toBeNull()
        ->and($rows[$week]->status)->toBe('failed')
        ->and($rows[$week]->next_attempt_at)->toBeNull()
        ->and($rows->has($month))->toBeFalse()
        ->and($this->owner->table('webhook_endpoints')->where('id', $gone)->exists())->toBeFalse()
        ->and($this->owner->table('webhook_endpoints')->where('id', $live)->exists())->toBeTrue();
});

it('drops the previous secret once its 24-hour overlap is over', function () {
    $endpoint = whMake($this);
    $this->owner->table('webhook_endpoints')->where('id', $endpoint)->update(['previous_secret_sealed' => 'old-envelope', 'previous_until' => now()->subMinute()]);
    $live = whMake($this);
    $this->owner->table('webhook_endpoints')->where('id', $live)->update(['previous_secret_sealed' => 'still-signing', 'previous_until' => now()->addHour()]);

    Artisan::call('webhooks:prune');

    expect($this->owner->table('webhook_endpoints')->where('id', $endpoint)->value('previous_secret_sealed'))->toBeNull()
        ->and($this->owner->table('webhook_endpoints')->where('id', $live)->value('previous_secret_sealed'))->toBe('still-signing');
});

it('switches off an endpoint failing for 3 days and one whose creator lost the admin role, in the nightly sweep', function () {
    $failing = whMake($this);
    $orphan = whMake($this, 'owner');
    $this->owner->table('webhook_endpoints')->where('id', $failing)->update(['failing_since' => now()->subDays(3)->subMinute()]);
    $this->owner->table('workspace_members')->where('workspace_id', $this->ws['id'])->where('sub', $this->t['owner'])->update(['role' => 'member']);
    try {
        Artisan::call('webhooks:prune');
    } finally {
        $this->owner->table('workspace_members')->where('workspace_id', $this->ws['id'])->where('sub', $this->t['owner'])->update(['role' => 'owner']);
    }

    expect($this->owner->table('webhook_endpoints')->where('id', $failing)->value('disabled_reason'))->toBe('failing')
        ->and($this->owner->table('webhook_endpoints')->where('id', $orphan)->value('disabled_reason'))->toBe('creator_lost_access');
});

it('queues only what is due, live and in a live workspace (webhooks:dispatch)', function () {
    $endpoint = whMake($this);
    $due = whDelivery($this, $endpoint, []);
    whDelivery($this, $endpoint, ['next_attempt_at' => now()->addHour()]);
    whDelivery($this, $endpoint, ['status' => 'succeeded', 'next_attempt_at' => null]);

    Artisan::call('webhooks:dispatch');

    // The sync queue ran the job: exactly the due one was sent.
    expect($this->wire->sent)->toHaveCount(1)
        ->and($this->wire->sent[0]->headers['X-VentTask-Delivery'])->toBe('dlv_'.$due)
        ->and($this->owner->table('webhook_deliveries')->where('id', $due)->value('status'))->toBe('succeeded');
});

it('spec 18: an erased creator\'s endpoints lose the creator and switch off; the other admins hear it', function () {
    $endpoint = whMake($this);
    $this->owner->table('webhook_endpoints')->where('id', $endpoint)->update(['deleted_by' => $this->t['admin']]);
    $queued = whDelivery($this, $endpoint, []);

    event(new AccountErased($this->t['admin'], null, null));

    $delivery = $this->owner->table('webhook_deliveries')->where('id', $queued)->first();
    expect($delivery->built_for)->toBeNull()->and($delivery->payload)->toBeNull()->and($delivery->status)->toBe('failed');

    $row = $this->owner->table('webhook_endpoints')->where('id', $endpoint)->first();
    expect($row->created_by)->toBeNull()
        ->and($row->deleted_by)->toBeNull()
        ->and($row->disabled_reason)->toBe('creator_erased')
        ->and($this->owner->table('outbox')->where('event', 'like', '%WebhookEndpointDisabled')->where('payload->endpoint_id', $endpoint)->exists())->toBeTrue();
});
