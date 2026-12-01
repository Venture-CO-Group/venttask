<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.9 (Figma 146:24278 dev note 2): a workspace's AI requests this calendar month (UTC) against its
 * monthly quota (config; HUMAN-QUEUE H44 sets the budget). Every request that reached the model
 * counts, whatever became of its plan. Extra 7: a daily quota (UTC day) beside the monthly one. Read in the workspace's scope (RLS).
 */
final class AssistantUsage
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @param  ConnectionInterface|null  $on  the AI ledger's connection while it reserves (PlanWithAssistant) */
    public function thisMonth(string $workspaceId, ?ConnectionInterface $on = null): int
    {
        return (int) ($on ?? $this->db)->table('ai_requests')->where('workspace_id', $workspaceId)
            ->where('created_at', '>=', now()->utc()->startOfMonth())->where('status', '<>', 'unavailable')->count();
    }

    /** Extra 7: the requests of this UTC day — counted the same way as the month's. */
    public function today(string $workspaceId, ?ConnectionInterface $on = null): int
    {
        return (int) ($on ?? $this->db)->table('ai_requests')->where('workspace_id', $workspaceId)
            ->where('created_at', '>=', now()->utc()->startOfDay())->where('status', '<>', 'unavailable')->count();
    }

    public function dailyQuota(): int
    {
        return max(0, (int) config('venttask.ai.daily_requests', 100));
    }

    /** Seconds until the daily quota resets (the next UTC midnight). */
    public function secondsToDailyReset(): int
    {
        $now = now()->utc();

        return max(1, (int) $now->copy()->addDay()->startOfDay()->diffInSeconds($now, true));
    }

    public function quota(): int
    {
        return max(0, (int) config('venttask.ai.monthly_requests', 500));
    }
}
