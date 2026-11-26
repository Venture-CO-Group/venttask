<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\OrderMyDay;
use App\Modules\Tasks\Application\Actions\PlanMyDay;
use App\Modules\Tasks\Application\Actions\QuickAddTask;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Http\Requests\PlanMyDayRequest;
use App\Modules\Tasks\Http\Requests\QuickAddRequest;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MyDayController
{
    /** GET /api/v1/me/day?workspace=all|<id> — personal scope, every active membership. */
    public function show(Request $request, WorkspaceContext $context, MyWorkspaces $workspaces, MyDay $day): JsonResponse
    {
        $memberships = $workspaces->handle($context->sub);
        $filter = $request->query('workspace', 'all');
        if (! is_string($filter) || ($filter !== 'all' && ! in_array($filter, array_column($memberships, 'id'), true))) {
            throw new ResourceNotFound;
        }

        return new JsonResponse([
            ...$day->handle($context->sub, $memberships, $filter === 'all' ? null : $filter),
            'workspaces' => array_map(fn (array $m): array => ['id' => $m['id'], 'slug' => $m['slug'], 'name' => $m['name']], $memberships),
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** PUT /api/v1/me/day/order — the open Today list, top to bottom, across workspaces. */
    public function order(Request $request, WorkspaceContext $context, MyWorkspaces $workspaces, OrderMyDay $order): JsonResponse
    {
        $ids = $request->validate([
            'task_ids' => ['required', 'array', 'min:1', 'max:500'],
            'task_ids.*' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/', 'distinct'],
        ])['task_ids'];
        $order->handle($context, $workspaces->handle($context->sub), array_values(array_map('strval', $ids)));

        return new JsonResponse(['data' => ['task_ids' => $ids]]);
    }

    public function parse(QuickAddRequest $request, WorkspaceContext $context, QuickAddTask $quickAdd): JsonResponse
    {
        $result = $quickAdd->parse($context, (string) $request->validated('text'), app()->getLocale(), $request->literal());

        return new JsonResponse(['data' => ['title' => $result->title, 'tokens' => $result->tokens]]);
    }

    public function quickAdd(QuickAddRequest $request, WorkspaceContext $context, QuickAddTask $quickAdd, TaskAccess $access, TaskView $view): JsonResponse
    {
        $task = $quickAdd->handle($context, (string) $request->validated('text'), app()->getLocale(), $request->literal());

        return new JsonResponse(['data' => $view->of($task, $access->roleFor($context, $task), $context)], 201);
    }

    public function plan(PlanMyDayRequest $request, string $slug, string $task, WorkspaceContext $context, PlanMyDay $plan): JsonResponse
    {
        /** @var array{date?: string|null, after_id?: string|null, before_id?: string|null} $at */
        $at = $request->validated();

        return new JsonResponse(['data' => ['task_id' => $task, 'date' => $plan->plan($context, $task, $at)]]);
    }

    public function unplan(string $slug, string $task, WorkspaceContext $context, PlanMyDay $plan): JsonResponse
    {
        $undo = $plan->remove($context, $task);

        return new JsonResponse([
            'data' => ['task_id' => $task, 'date' => null],
            'undo_token' => $undo?->token,
            'undo_expires_at' => $undo?->expiresAt->format(DATE_ATOM),
        ]);
    }
}
