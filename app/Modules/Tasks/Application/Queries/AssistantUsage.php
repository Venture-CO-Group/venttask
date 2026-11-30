<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.9 (Figma 146:24278 dev note 2): a workspace's AI requests this calendar month (UTC) against its
 * monthly quota (config; HUMAN-QUEUE H44 sets the budget). Every request that reached the model
 * counts, whatever became of its plan. Read in the workspace's scope (RLS).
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

    public function quota(): int
    {
        return max(0, (int) config('venttask.ai.monthly_requests', 500));
    }
}
