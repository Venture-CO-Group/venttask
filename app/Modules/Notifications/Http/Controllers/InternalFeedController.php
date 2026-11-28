<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Application\Queries\Inbox;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/internal/v1/users/{sub}/notifications?cursor= — for ventHub's cross-app feed: the
 * person's Inbox (what they may still see, from their own workspaces), newest first, cursor-paged.
 */
final class InternalFeedController
{
    public function __invoke(Request $request, string $sub, AsPerson $person, MyWorkspaces $workspaces, Inbox $inbox): JsonResponse
    {
        $cursor = $request->query('cursor');
        $page = $person->run($sub, function () use ($sub, $workspaces, $inbox, $cursor): ?array {
            $memberships = $workspaces->handle($sub);

            return $memberships === [] ? null : $inbox->handle($sub, $memberships, null, 'all', is_string($cursor) ? $cursor : null, 30);
        });
        if ($page === null) {
            throw new ResourceNotFound;
        }
        $base = rtrim((string) config('app.url'), '/');
        $items = $page['data'] ?? $page['items'] ?? [];

        return new JsonResponse([
            'data' => array_map(fn (array $n): array => [
                'id' => $n['id'],
                'kind' => $n['kind'],
                'workspace' => $n['workspace'] === null ? null : ['slug' => $n['workspace']['slug'], 'name' => $n['workspace']['name']],
                'task' => $n['task'] === null ? null : ['id' => $n['task']['id'], 'title' => $n['task']['title']],
                'actor' => $n['actor']['name'] ?? null,
                'read' => $n['read'],
                'created_at' => $n['created_at'] ?? null,
                'url' => $n['workspace'] === null ? null : $base.($n['link'] ?? ($n['task'] === null ? "/w/{$n['workspace']['slug']}/inbox" : "/w/{$n['workspace']['slug']}?task={$n['task']['id']}")),
            ], $items),
            'next_cursor' => $page['next_cursor'] ?? null,
        ], 200, ['Cache-Control' => 'no-store, private']);
    }
}
