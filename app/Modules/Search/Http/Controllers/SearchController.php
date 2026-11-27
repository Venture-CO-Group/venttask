<?php

declare(strict_types=1);

namespace App\Modules\Search\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Search\Application\Queries\SearchEverything;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/search?q=&workspace={id|all} — ⌘K across my memberships (spec 7.6). Thin. */
final class SearchController
{
    public function __invoke(Request $request, WorkspaceContext $context, MyWorkspaces $workspaces, SearchEverything $search): JsonResponse
    {
        $memberships = $workspaces->handle($context->sub);
        $workspace = $request->query('workspace', 'all');
        if (! is_string($workspace) || ($workspace !== 'all' && ! in_array($workspace, array_column($memberships, 'id'), true))) {
            throw new ResourceNotFound; // not mine: as if it did not exist
        }
        $q = $request->query('q', '');

        return new JsonResponse(['data' => $search->handle(
            $context->sub,
            $workspace === 'all' ? $memberships : array_values(array_filter($memberships, fn (array $m): bool => $m['id'] === $workspace)),
            is_string($q) ? $q : '',
        )]);
    }
}
