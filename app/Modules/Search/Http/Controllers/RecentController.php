<?php

declare(strict_types=1);

namespace App\Modules\Search\Http\Controllers;

use App\Modules\Search\Application\Actions\RecordRecentItem;
use App\Modules\Search\Application\Queries\RecentItems;
use App\Modules\Search\Http\Requests\RecentRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** M6.1 U2: "Recently opened" in this workspace — the ⌘K empty state and My Day's "Jump back in". */
final class RecentController
{
    public function index(RecentRequest $request, WorkspaceContext $context, RecentItems $recent): JsonResponse
    {
        return new JsonResponse(['data' => $recent->handle($context, (int) ($request->validated('limit') ?? RecentItems::MAX))]);
    }

    public function task(string $slug, string $task, WorkspaceContext $context, RecordRecentItem $record): Response
    {
        $record->handle($context, 'task', $task);

        return response()->noContent();
    }

    public function project(string $slug, string $project, WorkspaceContext $context, RecordRecentItem $record): Response
    {
        $record->handle($context, 'project', $project);

        return response()->noContent();
    }

    /** M7.2 (a): a project doc was opened. */
    public function doc(string $slug, string $doc, WorkspaceContext $context, RecordRecentItem $record): Response
    {
        $record->handle($context, 'doc', $doc);

        return response()->noContent();
    }
}
