<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Actions\ManagePersonalIntegrations;
use App\Modules\Tasks\Application\Queries\PersonalIntegrations;
use App\Modules\Tasks\Http\Requests\CalendarFeedRequest;
use App\Modules\Tasks\Http\Requests\InboundTargetRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/**
 * M6.8 I1 / I2: Settings · Integrations (Figma 136:17085). Always the signed-in person's own (no sub
 * in any URL); under the workspace the modal was opened in, so Regenerate and Turn off carry the
 * usual Undo (rule 4). The answers carry the secrets: never stored by a cache.
 */
final class IntegrationsController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function show(string $slug, WorkspaceContext $context, PersonalIntegrations $view): JsonResponse
    {
        return new JsonResponse(['data' => $view->for($context->sub)], 200, self::NO_STORE);
    }

    /** POST …/calendar or …/email: the first secret (201), or a new one in place of the live one (200 + Undo). */
    public function issue(string $slug, string $kind, WorkspaceContext $context, ManagePersonalIntegrations $manage, PersonalIntegrations $view): JsonResponse
    {
        $issued = $manage->issue($context, $kind);

        return new JsonResponse([
            'data' => $view->for($context->sub),
            'undo_token' => $issued['undo']?->token,
            'undo_expires_at' => $issued['undo']?->expiresAt->format(DATE_ATOM),
        ], $issued['undo'] === null ? 201 : 200, self::NO_STORE);
    }

    public function revoke(string $slug, string $kind, WorkspaceContext $context, ManagePersonalIntegrations $manage, PersonalIntegrations $view): JsonResponse
    {
        $undo = $manage->revoke($context, $kind);

        return new JsonResponse(['data' => $view->for($context->sub), 'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)], 200, self::NO_STORE);
    }

    public function updateCalendar(CalendarFeedRequest $request, string $slug, WorkspaceContext $context, ManagePersonalIntegrations $manage, PersonalIntegrations $view): JsonResponse
    {
        /** @var array{project_ids?: list<string>, include_description?: bool} $changes */
        $changes = $request->validated();
        $manage->updateCalendar($context, $changes);

        return new JsonResponse(['data' => $view->for($context->sub)], 200, self::NO_STORE);
    }

    public function updateEmail(InboundTargetRequest $request, string $slug, WorkspaceContext $context, ManagePersonalIntegrations $manage, PersonalIntegrations $view): JsonResponse
    {
        $project = $request->validated('project_id');
        $manage->updateEmailTarget($context, (string) $request->validated('workspace_id'), is_string($project) ? $project : null);

        return new JsonResponse(['data' => $view->for($context->sub)], 200, self::NO_STORE);
    }
}
