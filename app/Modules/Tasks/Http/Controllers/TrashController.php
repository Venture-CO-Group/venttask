<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ListProjects;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tasks\Application\Actions\EmptyTrash;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Application\Queries\Trash;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The trash (spec 8.5, Figma 116:5931): deleted projects and tasks, restorable for 30 days, or removed for good. Thin. */
final class TrashController
{
    public function __invoke(WorkspaceContext $context, Trash $trash, ListProjects $projects, ProjectNames $names, ProfileNames $people): JsonResponse
    {
        $days = (int) config('venttask.trash.retention_days');
        $tasks = $trash->tasks($context);
        $trashedProjects = $projects->trashed($context);
        $from = $trash->projectsOf(array_map(fn (Task $t): string => (string) $t->root_id, $tasks));
        $projectNames = $names->of(array_values(array_unique(array_merge(...array_values($from) ?: [[]]))), [])['projects'];
        $who = $people->of(array_values(array_unique(array_filter([
            ...array_map(fn (Task $t): ?string => $t->deleted_by, $tasks), ...array_column($trashedProjects, 'deleted_by'),
        ]))));
        $expires = fn (?string $deletedAt): ?string => $deletedAt === null ? null : (new \DateTimeImmutable($deletedAt))->modify("+{$days} days")->format(DATE_ATOM);

        Task::loadAssignees($tasks);

        return new JsonResponse([
            'retention_days' => $days,
            'can_empty' => in_array($context->role, ['owner', 'admin'], true),
            'projects' => array_map(fn (array $p): array => [...$p, 'deleted_by_name' => $who[(string) $p['deleted_by']] ?? '', 'expires_at' => $expires($p['deleted_at'])], $trashedProjects),
            'tasks' => array_map(function (Task $t) use ($from, $projectNames, $who, $expires): array {
                $deletedAt = $t->deleted_at?->utc()->toIso8601ZuluString();
                $first = ($from[(string) $t->root_id] ?? [])[0] ?? null;

                return [
                    ...TaskView::fields($t), 'deleted_at' => $deletedAt, 'deleted_by' => $t->deleted_by,
                    'deleted_by_name' => $who[(string) $t->deleted_by] ?? '', 'expires_at' => $expires($deletedAt),
                    'from' => $first === null ? null : ($projectNames[$first]['name'] ?? null),
                ];
            }, $tasks),
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** Settings · Trash, inside the workspace's shell; guests have no settings pages. */
    public function page(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return Inertia::render('Settings/Trash', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    public function purgeTask(string $slug, string $task, WorkspaceContext $context, EmptyTrash $empty): JsonResponse
    {
        $empty->task($context, $task);

        return new JsonResponse(['data' => ['id' => $task]]);
    }

    public function purgeProject(string $slug, string $project, WorkspaceContext $context, EmptyTrash $empty): JsonResponse
    {
        $empty->project($context, $project);

        return new JsonResponse(['data' => ['id' => $project]]);
    }

    public function empty(WorkspaceContext $context, EmptyTrash $empty): JsonResponse
    {
        return new JsonResponse(['data' => $empty->everything($context)]);
    }
}
