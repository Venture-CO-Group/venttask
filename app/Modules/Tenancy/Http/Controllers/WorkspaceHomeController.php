<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class WorkspaceHomeController
{
    public function __invoke(WorkspaceContext $context): Response
    {
        $workspace = DB::table('workspaces')->where('id', $context->workspaceId)->firstOrFail(['id', 'slug', 'name']);

        return Inertia::render('Workspace/Home', [
            'workspace' => [
                'id' => $workspace->id,
                'slug' => $workspace->slug,
                'name' => $workspace->name,
                'role' => $context->role,
            ],
        ]);
    }
}
