<?php

declare(strict_types=1);

use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\FakeClaudeAssistant;

/*
 * Re-review S-1 (M6.9): the AI quota on its real ledger connection (pgsql_ai, its own session). The
 * reservation commits in a short transaction of its own, before the model is called, and nothing —
 * no advisory lock, no open transaction on the ledger — is held while the model thinks. A reservation
 * lock held by a concurrent request answers 429 ai_busy at once (never waits); a pending row of a
 * request that died is closed and never blocks. Two sessions are needed, so this file commits its rows
 * (no DatabaseTransactions) and cleans up its ai_requests rows.
 */
beforeEach(function () {
    config(['venttask.ai.ledger_connection' => 'pgsql_ai']);
    $this->ai = new FakeClaudeAssistant;
    app()->instance(ClaudeAssistant::class, $this->ai);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->owner = DB::connection('pgsql_owner');
    $this->actingAs(Api::user($this->t['owner']));
    $this->patchJson(Api::url($this->ws, 'workspace-integrations/ai'), ['enabled' => true])->assertOk();
    RateLimiter::clear('ai:user:'.$this->t['owner']);
    RateLimiter::clear('ai:workspace:'.$this->ws['id']);
});

afterEach(function () {
    $this->owner->table('ai_requests')->where('workspace_id', $this->ws['id'])->delete();
});

function ledgerPlan(object $test): TestResponse
{
    return $test->postJson(Api::url($test->ws, 'assistant/plan'), ['prompt' => 'Plan the event', 'locale' => 'en'], Api::key());
}

function ledgerCalls(): array
{
    return [['name' => 'create_project', 'input' => ['ref' => 'p1', 'name' => 'Heritage day']]];
}

/** Is the workspace's quota lock held by any session right now? */
function ledgerLocked(object $test): bool
{
    return (bool) $test->owner->selectOne("select exists(select 1 from pg_locks where locktype = 'advisory' and granted and objsubid = 1
        and ((classid::bigint << 32) | objid::bigint) = hashtext(?)::bigint) as l", ['venttask:ai:quota:'.$test->ws['id']])->l;
}

it('commits the reservation before the model is called and holds no lock while the model thinks', function () {
    $seen = null;
    $this->ai->willPlan(function () use (&$seen): array {
        // Another session (another request) sees the pending row: it is committed and counts.
        $seen = [
            'pending' => $this->owner->table('ai_requests')->where('workspace_id', $this->ws['id'])->where('status', 'pending')->count(),
            'locked' => ledgerLocked($this),
            'ledger_in_transaction' => DB::connection('pgsql_ai')->transactionLevel() > 0,
        ];

        return ledgerCalls();
    });

    $plan = ledgerPlan($this)->assertOk();

    expect($seen)->toBe(['pending' => 1, 'locked' => false, 'ledger_in_transaction' => false])
        ->and($this->owner->table('ai_requests')->where('id', $plan->json('data.request_id'))->value('status'))->toBe('planned');
});

it('counts a concurrent request\'s committed reservation against the quota', function () {
    config(['venttask.ai.monthly_requests' => 1]);
    $this->owner->table('ai_requests')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'sub' => $this->t['member'], 'status' => 'pending',
        'tool_names' => '[]', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->ai->willPlan(ledgerCalls());

    ledgerPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_quota_exceeded');
    expect($this->ai->requests)->toHaveCount(0);
});

it('counts a concurrent request\'s committed reservation against the daily quota too (extra 7)', function () {
    config(['venttask.ai.daily_requests' => 1, 'venttask.ai.monthly_requests' => 500]);
    $this->owner->table('ai_requests')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'sub' => $this->t['member'], 'status' => 'pending',
        'tool_names' => '[]', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->ai->willPlan(ledgerCalls());

    ledgerPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_daily_quota')->assertHeader('Retry-After');
    expect($this->ai->requests)->toHaveCount(0)
        ->and(ledgerLocked($this))->toBeFalse();
});

it('answers 429 ai_busy at once while another session holds the workspace\'s reservation lock', function () {
    $this->ai->willPlan(ledgerCalls());
    $this->owner->beginTransaction();
    try {
        $this->owner->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:ai:quota:'.$this->ws['id']]);

        ledgerPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_busy')->assertHeader('Retry-After');
    } finally {
        $this->owner->rollBack();
    }
    expect($this->ai->requests)->toHaveCount(0)
        ->and($this->owner->table('ai_requests')->where('workspace_id', $this->ws['id'])->count())->toBe(0);

    ledgerPlan($this)->assertOk();
});

it('closes a reservation left pending by a request that died; it never blocks the next one', function () {
    config(['venttask.ai.monthly_requests' => 2, 'venttask.ai.pending_timeout_seconds' => 180]);
    $stuck = (string) Str::ulid();
    $this->owner->table('ai_requests')->insert([
        'id' => $stuck, 'workspace_id' => $this->ws['id'], 'sub' => $this->t['member'], 'status' => 'pending',
        'tool_names' => '[]', 'created_at' => now()->subMinutes(4), 'updated_at' => now()->subMinutes(4),
    ]);
    $this->ai->willPlan(ledgerCalls());

    ledgerPlan($this)->assertOk();

    // Closed as failed — it still counts (it may have reached the model), but holds nothing.
    expect($this->owner->table('ai_requests')->where('id', $stuck)->value('status'))->toBe('failed')
        ->and(ledgerLocked($this))->toBeFalse();
});

it('does not count a reservation the model turned out to be unavailable for (N-5)', function () {
    config(['venttask.ai.monthly_requests' => 1]);
    $this->ai->willPlan(function (): array {
        throw AssistantRefused::unavailable();
    })->willPlan(ledgerCalls());

    ledgerPlan($this)->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');
    // The row is committed as `unavailable` (the request's 503 rolled back nothing of it) …
    expect($this->owner->table('ai_requests')->where('workspace_id', $this->ws['id'])->pluck('status')->all())->toBe(['unavailable']);

    // … and the month's only request is still free.
    ledgerPlan($this)->assertOk();
    expect($this->ai->requests)->toHaveCount(2);
});

it('keeps a failed plan counted even though the request answered 502', function () {
    config(['venttask.ai.monthly_requests' => 1]);
    $this->ai->willPlan(function (): array {
        throw AssistantRefused::failed();
    })->willPlan(ledgerCalls());

    ledgerPlan($this)->assertStatus(502)->assertJsonPath('code', 'ai_failed');
    ledgerPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_quota_exceeded');
});
