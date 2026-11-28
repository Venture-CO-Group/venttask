<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/internal/v1/users/{sub}/today — for ventHub's tile ("today's tasks", spec 4): the
 * person's overdue and today counts and up to 20 tasks, from their own workspaces only (RLS in
 * their personal scope). Ids, titles and links; no descriptions.
 */
final class InternalTodayController
{
    private const LIMIT = 20;

    public function __invoke(string $sub, AsPerson $person, MyWorkspaces $workspaces, MyDay $day): JsonResponse
    {
        $result = $person->run($sub, function () use ($sub, $workspaces, $day): ?array {
            $memberships = $workspaces->handle($sub);

            return $memberships === [] ? null : $day->handle($sub, $memberships);
        });
        if ($result === null) {
            throw new ResourceNotFound;
        }
        $base = rtrim((string) config('app.url'), '/');
        $items = array_slice([...$result['blocks']['overdue'], ...$result['blocks']['today']], 0, self::LIMIT);

        return new JsonResponse(['data' => [
            'date' => $result['today'],
            'counts' => ['overdue' => count($result['blocks']['overdue']), 'today' => count($result['blocks']['today']), 'done_today' => count($result['blocks']['done'])],
            'tasks' => array_map(fn (array $t): array => [
                'id' => (string) $t['id'],
                'title' => (string) $t['title'],
                'due_date' => $t['due_date'] ?? null,
                'workspace' => ['slug' => $t['workspace']['slug'], 'name' => $t['workspace']['name']],
                'url' => "{$base}/w/{$t['workspace']['slug']}?task={$t['id']}",
            ], $items),
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }
}
