<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class MyWorkspacesController
{
    public function __invoke(WorkspaceContext $context, MyWorkspaces $workspaces): JsonResponse
    {
        return new JsonResponse(['workspaces' => $workspaces->handle($context->sub)], 200, ['Cache-Control' => 'no-store, private']);
    }
}
