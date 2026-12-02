<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Controllers;

use App\Modules\Api\Application\Actions\ManageApiTokens;
use App\Modules\Api\Application\Queries\ApiTokenList;
use App\Modules\Api\Http\Requests\CreateApiTokenRequest;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Workspace settings → API keys (M7.6, Figma 167:26622). Session only — never reachable with a key
 * (no `api.token` mark). The page carries no key data: the list is fetched, the secret is only in
 * the create response.
 */
final class ApiTokensController
{
    public function page(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        self::requireMember($context);

        return Inertia::render('Settings/ApiKeys', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    public function index(WorkspaceContext $context, ApiTokenList $list): JsonResponse
    {
        self::requireMember($context);

        return new JsonResponse(['data' => $list->handle($context), 'can_see_all' => ApiTokenList::seesAll($context)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function store(CreateApiTokenRequest $request, WorkspaceContext $context, ManageApiTokens $tokens): JsonResponse
    {
        $issued = $tokens->issue($context, $request->name(), $request->scope(), $request->expiresAt());

        return new JsonResponse(['data' => $issued['data'], 'token' => $issued['token']], 201, ['Cache-Control' => 'no-store, private']);
    }

    public function destroy(string $slug, string $token, WorkspaceContext $context, ManageApiTokens $tokens): JsonResponse
    {
        $revoked = $tokens->revoke($context, $token);

        return new JsonResponse([
            'data' => $revoked['data'],
            'undo_token' => $revoked['undo']->token,
            'undo_expires_at' => $revoked['undo']->expiresAt->format(DATE_ATOM),
        ]);
    }

    private static function requireMember(WorkspaceContext $context): void
    {
        if (! in_array($context->role, ['owner', 'admin', 'member'], true)) {
            throw new ResourceNotFound;
        }
    }
}
