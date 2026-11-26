<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class WorkspaceMembersController
{
    public function __invoke(WorkspaceContext $context, WorkspaceMembers $members): JsonResponse
    {
        return new JsonResponse(['data' => $members->handle($context)], 200, ['Cache-Control' => 'no-store, private']);
    }
}
