<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\AssistantUsage;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use App\Modules\Tasks\Domain\Contracts\InboundMail;
use App\Modules\Tenancy\Application\Actions\ManageWorkspaceIntegrations;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M6.8 G1 (Figma 146:24278 + dev notes 1, 3): Settings · Integrations of a workspace. Owners and admins
 * change it; members see the same page read-only; guests have no settings pages. The cards show the
 * drivers' live state (Null drivers: "Waiting for …" — HUMAN-QUEUE items, not errors). The AI switch
 * (M6.9) joins the same page and table. Thin: the rules live in ManageWorkspaceIntegrations.
 */
final class WorkspaceIntegrationsController
{
    public function page(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return Inertia::render('Settings/Integrations', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    public function show(string $slug, WorkspaceContext $context, WorkspaceIntegrations $integrations, CloudDriveLinker $drive, InboundMail $mail, TokenSealer $sealer, ClaudeAssistant $assistant, AssistantUsage $usage): JsonResponse
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return new JsonResponse(['data' => [
            'can_manage' => in_array($context->role, ['owner', 'admin'], true),
            'google_drive' => [...$integrations->of((string) $context->workspaceId, 'google_drive'), 'available' => $drive->available()],
            // M6.9 (dev note 2): on / off, whether a model is set up (H44), this month's requests and the quota.
            'ai' => [
                'enabled' => $integrations->of((string) $context->workspaceId, 'ai')['enabled'],
                'available' => $assistant->available(),
                'used' => $usage->thisMonth((string) $context->workspaceId),
                'quota' => $usage->quota(),
            ],
            // E-mail to task is behind a flag (off: backlog M7) — the card is not shown at all then.
            'email' => ['enabled' => (bool) config('venttask.features.mail_in'), 'accepting' => $mail->accepting()],
            'calendar' => ['ready' => true],
            'asana' => ['ready' => $sealer->available()],
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function update(Request $request, string $slug, string $kind, WorkspaceContext $context, ManageWorkspaceIntegrations $manage): JsonResponse
    {
        /** @var array<string, mixed> $changes */
        $changes = $request->only(['enabled', 'allowed_domains']);

        return new JsonResponse(['data' => $manage->update($context, $kind, $changes)]);
    }
}
