<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Actions\ClaudeProjectLinks;
use App\Modules\Tasks\Http\Requests\ClaudeProjectLinkRequest;
use App\Modules\Tasks\Http\Resources\ClaudeProjectLinkResource;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M7.14 (Figma 167:26650): a project's or task's Claude project link — read, link / edit (PUT, one per
 * subject), unlink (Undo). Thin: the rules live in ClaudeProjectLinks.
 */
final class ClaudeProjectLinkController
{
    public function __construct(private readonly ClaudeProjectLinks $links) {}

    public function showProject(string $slug, string $project, WorkspaceContext $context): JsonResponse
    {
        return $this->show($context, 'project', $project);
    }

    public function showTask(string $slug, string $task, WorkspaceContext $context): JsonResponse
    {
        return $this->show($context, 'task', $task);
    }

    public function linkProject(Request $request, string $slug, string $project, WorkspaceContext $context): JsonResponse
    {
        return $this->link($request, $context, 'project', $project);
    }

    public function linkTask(Request $request, string $slug, string $task, WorkspaceContext $context): JsonResponse
    {
        return $this->link($request, $context, 'task', $task);
    }

    public function unlinkProject(string $slug, string $project, WorkspaceContext $context): JsonResponse
    {
        return $this->unlink($context, 'project', $project);
    }

    public function unlinkTask(string $slug, string $task, WorkspaceContext $context): JsonResponse
    {
        return $this->unlink($context, 'task', $task);
    }

    private function show(WorkspaceContext $context, string $type, string $id): JsonResponse
    {
        $role = $this->links->role($context, $type, $id);
        $link = $this->links->find($type, $id);

        return new JsonResponse(
            ['data' => $link === null ? null : ClaudeProjectLinkResource::of($link), 'meta' => ['can_edit' => $role->canEditTasks()]],
            200,
            ['Cache-Control' => 'no-store, private'],
        );
    }

    private function link(Request $request, WorkspaceContext $context, string $type, string $id): JsonResponse
    {
        $this->links->role($context, $type, $id); // an invisible subject is 404 before any validation
        $input = $request->validate(ClaudeProjectLinkRequest::rules());
        $label = $input['label'] ?? null;
        $result = $this->links->link($context, $type, $id, (string) $input['url'], is_string($label) ? $label : null);

        return new JsonResponse(['data' => ClaudeProjectLinkResource::of($result['link']), 'meta' => ['can_edit' => true]], $result['created'] ? 201 : 200);
    }

    private function unlink(WorkspaceContext $context, string $type, string $id): JsonResponse
    {
        $undo = $this->links->unlink($context, $type, $id);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}
