<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Tasks\Application\Queries\AssistantUsage;
use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Assistant\AssistantTools;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * M6.9 / M7.12 (ADR-0016, ADR-0025): what every AI request shares, whatever its purpose (plan,
 * breakdown, summary) — one quota, one ledger, one set of limits:
 *
 *  (who may ask at all — not a guest, AI on in the workspace — is PlanWithAssistant::guard);
 *  - the per-person and per-workspace rate limits;
 *  - one of the server's few live slots (a Cache-lock semaphore, venttask.ai.concurrency);
 *  - the quota RESERVED, not checked-then-used: a `pending` row inserted under the workspace's advisory
 *    lock in a short transaction of its own on the ledger connection (re-review S-1: nothing is held
 *    while the model thinks), counted against the monthly and the daily quota;
 *  - the result recorded in another short transaction — ids, counts, tool names, a hash — and logged
 *    the same way: never the prompt, the workspace data, the plan or the summary.
 */
final class AssistantLedger
{
    /** @var array<string, string> request id → purpose, for the log line */
    private array $purposes = [];

    public function __construct(
        private readonly ClaudeAssistant $assistant,
        private readonly AssistantUsage $usage,
        private readonly WorkspaceScope $scope,
        private readonly ConnectionResolverInterface $connections,
    ) {}

    /**
     * Everything before the model is called: a model at all (Null driver → 503), the rate limits, a
     * live slot (held until $work returns) and the reserved quota row. $work gets the row's id.
     *
     * @template T
     *
     * @param  callable(string): T  $work
     * @return T
     */
    public function run(WorkspaceContext $context, string $purpose, callable $work): mixed
    {
        if (! in_array($purpose, AssistantTools::PURPOSES, true)) {
            throw new \InvalidArgumentException('Unknown AI purpose.');
        }
        if (! $this->assistant->available()) {
            throw AssistantRefused::unavailable();
        }
        $this->throttle($context);
        $slot = $this->slot($context);
        try {
            return $work($this->reserve($context, $purpose));
        } finally {
            $slot->release();
        }
    }

    private function throttle(WorkspaceContext $context): void
    {
        $scale = app()->environment('local') ? max(1, (int) config('venttask.throttle_multiplier', 1)) : 1;
        $limits = [
            'ai:user:'.$context->sub => (int) config('venttask.ai.per_user_per_minute', 6) * $scale,
            'ai:workspace:'.$context->workspaceId => (int) config('venttask.ai.per_workspace_per_minute', 30) * $scale,
        ];
        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, max(1, $max))) {
                throw AssistantRefused::rateLimited(RateLimiter::availableIn($key));
            }
        }
        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, 60);
        }
    }

    /**
     * One of the server's few live slots (venttask.ai.concurrency), so a handful of slow model calls
     * can never take every PHP worker. A slot frees itself after the deadline if its worker died.
     */
    private function slot(WorkspaceContext $context): Lock
    {
        $ttl = max(1, (int) config('venttask.ai.deadline_seconds', 90)) + 30;
        for ($i = 0; $i < max(1, (int) config('venttask.ai.concurrency', 2)); $i++) {
            $lock = Cache::lock('venttask:ai:slot:'.$i, $ttl);
            if ($lock->get()) {
                return $lock;
            }
        }
        Log::warning('ai.busy', ['event' => 'ai.busy', 'workspace_id' => $context->workspaceId]);

        throw AssistantRefused::busy((int) config('venttask.ai.busy_retry_after', 5));
    }

    /**
     * Under the workspace's advisory lock (tried, never waited for: taken → ai_busy), the month's and the
     * day's rows are counted and this request's `pending` row inserted, then committed — so two
     * concurrent requests can never both take the last slot. A reservation still pending after
     * venttask.ai.pending_timeout_seconds belongs to a request that died: closed as `failed` (it counts).
     */
    private function reserve(WorkspaceContext $context, string $purpose): string
    {
        return $this->scope->runOn($this->ledgerName(), $context, function () use ($context, $purpose): string {
            $db = $this->ledger();
            $locked = $db->selectOne('select pg_try_advisory_xact_lock(hashtext(?)) as ok', ['venttask:ai:quota:'.$context->workspaceId]);
            if (! (bool) ($locked->ok ?? false)) {
                throw AssistantRefused::busy((int) config('venttask.ai.busy_retry_after', 5));
            }
            $db->table('ai_requests')->where('workspace_id', $context->workspaceId)->where('status', 'pending')
                ->where('created_at', '<', now()->subSeconds(max(1, (int) config('venttask.ai.pending_timeout_seconds', 180))))
                ->update(['status' => 'failed', 'updated_at' => now()]);
            if ($this->usage->thisMonth((string) $context->workspaceId, $db) >= $this->usage->quota()) {
                throw AssistantRefused::quota();
            }
            if ($this->usage->today((string) $context->workspaceId, $db) >= $this->usage->dailyQuota()) {
                throw AssistantRefused::dailyQuota($this->usage->secondsToDailyReset());
            }
            $id = (string) Str::ulid();
            $db->table('ai_requests')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'sub' => $context->sub, 'status' => 'pending', 'purpose' => $purpose,
                'tool_names' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);

            $this->purposes[$id] = $purpose;

            return $id;
        });
    }

    /**
     * The request's outcome, in its own short transaction on the ledger connection: it stays whatever
     * the request's own transaction does (a 502 rolls the request back, but the call still counts).
     *
     * @param  list<string>  $tools
     */
    public function record(WorkspaceContext $context, string $id, string $status, ?string $model, int $in, int $out, array $tools, int $changes, ?string $hash): void
    {
        $this->scope->runOn($this->ledgerName(), $context, fn (): int => $this->ledger()->table('ai_requests')->where('id', $id)->update([
            'status' => $status, 'model' => $model, 'input_tokens' => $in, 'output_tokens' => $out,
            'tool_names' => json_encode($tools, JSON_THROW_ON_ERROR), 'change_count' => $changes, 'plan_hash' => $hash, 'updated_at' => now(),
        ]));
        // No prompt, no workspace data, no plan, no summary: ids, counts and tool names only.
        Log::info('ai.request', ['event' => 'ai.request', 'workspace_id' => $context->workspaceId, 'ai_request_id' => $id, 'purpose' => $this->purposes[$id] ?? null, 'status' => $status, 'model' => $model, 'input_tokens' => $in, 'output_tokens' => $out, 'tools' => $tools, 'changes' => $changes]);
    }

    private function ledgerName(): string
    {
        return (string) config('venttask.ai.ledger_connection', 'pgsql_ai');
    }

    private function ledger(): ConnectionInterface
    {
        return $this->connections->connection($this->ledgerName());
    }
}
