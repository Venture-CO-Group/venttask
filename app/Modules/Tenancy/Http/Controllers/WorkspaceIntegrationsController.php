<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Import\Domain\Contracts\MondayApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\AssistantUsage;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use App\Modules\Tasks\Domain\Contracts\InboundMail;
use App\Modules\Tenancy\Application\Actions\CheckGoogleAccess;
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

    public function show(string $slug, WorkspaceContext $context, WorkspaceIntegrations $integrations, CloudDriveLinker $drive, InboundMail $mail, TokenSealer $sealer, MondayApi $monday, ClaudeAssistant $assistant, AssistantUsage $usage, ProfileNames $names): JsonResponse
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }
        $manage = in_array($context->role, ['owner', 'admin'], true);
        // M6.10 (Figma 161:26595 / 161:26638 / 161:26695): off / waiting for the Google admin / on, and who turned it on.
        $google = $integrations->googleState((string) $context->workspaceId);
        $by = $google['enabled_by'];

        return new JsonResponse(['data' => [
            'can_manage' => $manage,
            'google_drive' => [
                ...$integrations->of((string) $context->workspaceId, 'google_drive'), 'available' => $drive->available(),
                'status' => $google['status'], 'requested_at' => $google['requested_at'],
                'enabled_by' => $by === null ? null : ($names->of([$by])[$by] ?? null),
                // The OAuth client's id (public) for the admin instructions to copy; admins only.
                'client_id' => $manage ? (config('venttask.google_drive.client_id') ?: null) : null,
            ],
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
            'monday' => ['ready' => $monday->available() && $sealer->available()],
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** M6.10 (Figma 161:26638): "Check now" — whether the Google admin has let the app in yet. */
    public function check(string $slug, WorkspaceContext $context, CheckGoogleAccess $check, WorkspaceIntegrations $integrations): JsonResponse
    {
        $check->now($context);

        return new JsonResponse(['data' => $integrations->googleState((string) $context->workspaceId)]);
    }

    public function update(Request $request, string $slug, string $kind, WorkspaceContext $context, ManageWorkspaceIntegrations $manage): JsonResponse
    {
        /** @var array<string, mixed> $changes */
        $changes = $request->only(['enabled', 'allowed_domains']);

        return new JsonResponse(['data' => $manage->update($context, $kind, $changes)]);
    }
}
