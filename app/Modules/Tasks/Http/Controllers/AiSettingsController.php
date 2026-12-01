<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\AssistantUsage;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Extra 7 (owner, 2026-11-30): Workspace settings → AI — the Claude assistant's switch (changed through
 * PATCH workspace-integrations/ai, owner / admin only), this month's and today's requests against the
 * quotas (read-only, from config). Members read it; guests have no settings pages (404).
 */
final class AiSettingsController
{
    public function page(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return Inertia::render('Settings/Ai', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    public function show(string $slug, WorkspaceContext $context, WorkspaceIntegrations $integrations, ClaudeAssistant $assistant, AssistantUsage $usage): JsonResponse
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }
        $workspace = (string) $context->workspaceId;
        $now = now()->utc();

        return new JsonResponse(['data' => [
            'can_manage' => in_array($context->role, ['owner', 'admin'], true),
            'enabled' => $integrations->of($workspace, 'ai')['enabled'],
            'available' => $assistant->available(),
            'month' => ['used' => $usage->thisMonth($workspace), 'quota' => $usage->quota(), 'resets_at' => $now->copy()->addMonthNoOverflow()->startOfMonth()->format(DATE_ATOM)],
            'day' => ['used' => $usage->today($workspace), 'quota' => $usage->dailyQuota(), 'resets_at' => $now->copy()->addDay()->startOfDay()->format(DATE_ATOM)],
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }
}
