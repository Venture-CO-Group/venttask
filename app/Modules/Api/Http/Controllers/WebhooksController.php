<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Controllers;

use App\Modules\Api\Application\Actions\ManageWebhookEndpoints;
use App\Modules\Api\Application\Queries\WebhookDeliveryLog;
use App\Modules\Api\Application\Queries\WebhookEndpointList;
use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Api\Domain\WebhookEvents;
use App\Modules\Api\Http\Requests\WebhookEndpointRequest;
use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings · Webhooks (ADR-0021, Figma 167:26626). Thin: every rule is in ManageWebhookEndpoints
 * (owners and admins only — anyone else gets 404 on the page and on every endpoint). Responses that
 * carry a secret are never cached (no-store) and never replayed by the idempotency layer.
 */
final class WebhooksController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function page(WorkspaceContext $context, WorkspaceSummary $summary, ManageWebhookEndpoints $manage): Response
    {
        $manage->authorize($context);

        return Inertia::render('Settings/Webhooks', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    public function index(string $slug, WorkspaceContext $context, ManageWebhookEndpoints $manage, WebhookEndpointList $list, WebhookTransport $transport): JsonResponse
    {
        $manage->authorize($context);

        return new JsonResponse(['data' => [
            'endpoints' => $list->all((string) $context->workspaceId),
            'events' => WebhookEvents::GROUPS,
            'entitled' => $manage->entitled($context),
            // WEBHOOKS_LIVE off: nothing leaves the server yet (HUMAN-QUEUE: the egress firewall).
            'available' => $transport->available(),
            'max_endpoints' => ManageWebhookEndpoints::MAX_ENDPOINTS,
        ]], 200, self::NO_STORE);
    }

    public function store(WebhookEndpointRequest $request, string $slug, WorkspaceContext $context, ManageWebhookEndpoints $manage): JsonResponse
    {
        $changes = $request->changes();
        $created = $manage->create($context, ['url' => (string) ($changes['url'] ?? ''), 'events' => $changes['events'] ?? [], 'project_id' => $changes['project_id'] ?? null]);

        return new JsonResponse(['data' => [...$created['endpoint'], 'secret' => $created['secret']]], 201, self::NO_STORE);
    }

    public function update(WebhookEndpointRequest $request, string $slug, string $endpoint, WorkspaceContext $context, ManageWebhookEndpoints $manage): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));

        return new JsonResponse(['data' => $manage->update($context, $endpoint, $version, $request->changes())], 200, self::NO_STORE);
    }

    public function active(Request $request, string $slug, string $endpoint, WorkspaceContext $context, ManageWebhookEndpoints $manage): JsonResponse
    {
        $manage->authorize($context);
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];

        return new JsonResponse(['data' => $manage->setActive($context, $endpoint, $version, (bool) $active)], 200, self::NO_STORE);
    }

    public function rotate(string $slug, string $endpoint, WorkspaceContext $context, ManageWebhookEndpoints $manage): JsonResponse
    {
        $rotated = $manage->rotate($context, $endpoint);

        return new JsonResponse(['data' => [...$rotated['endpoint'], 'secret' => $rotated['secret']]], 200, self::NO_STORE);
    }

    public function destroy(string $slug, string $endpoint, WorkspaceContext $context, ManageWebhookEndpoints $manage): JsonResponse
    {
        $undo = $manage->delete($context, $endpoint);

        return new JsonResponse(['data' => ['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]]);
    }

    public function ping(string $slug, string $endpoint, WorkspaceContext $context, ManageWebhookEndpoints $manage): JsonResponse
    {
        $result = $manage->ping($context, $endpoint);

        return new JsonResponse(['data' => ['ok' => $result->ok(), 'status' => $result->status, 'duration_ms' => $result->durationMs, 'error_code' => $result->ok() ? null : ($result->error ?? 'http_'.$result->status)]], 200, self::NO_STORE);
    }

    public function deliveries(Request $request, string $slug, string $endpoint, WorkspaceContext $context, ManageWebhookEndpoints $manage, WebhookDeliveryLog $log): JsonResponse
    {
        $manage->find($context, $endpoint, lock: false);
        $filter = $request->query('filter') === 'failed' ? 'failed' : 'all';
        $cursor = $request->query('cursor');

        return new JsonResponse(['data' => $log->page($endpoint, $filter, is_string($cursor) ? $cursor : null)], 200, self::NO_STORE);
    }

    public function retry(string $slug, string $endpoint, string $delivery, WorkspaceContext $context, ManageWebhookEndpoints $manage): JsonResponse
    {
        return new JsonResponse(['data' => $manage->retry($context, $endpoint, $delivery)]);
    }
}
