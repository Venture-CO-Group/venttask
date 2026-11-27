<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Http\Controllers;

use App\Modules\Collaboration\Application\Actions\Comments;
use App\Modules\Collaboration\Application\Queries\Timeline;
use App\Modules\Collaboration\Http\Requests\CommentRequest;
use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Comments and the task timeline (spec 8.2). Thin: every rule lives in the Comments action. */
final class CommentController
{
    public function timeline(Request $request, string $slug, string $task, WorkspaceContext $context, Timeline $timeline): JsonResponse
    {
        $filter = $request->query('filter') === 'comments' ? 'comments' : 'all';
        $cursor = $request->query('cursor');

        return new JsonResponse($timeline->handle($context, $task, $filter, is_string($cursor) ? $cursor : null));
    }

    public function store(CommentRequest $request, string $slug, string $task, WorkspaceContext $context, Comments $comments): JsonResponse
    {
        try {
            $id = $comments->post($context, $task, $request->body());
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }

        return new JsonResponse(['data' => ['id' => $id]], 201);
    }

    public function update(CommentRequest $request, string $slug, string $comment, WorkspaceContext $context, Comments $comments): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        try {
            $comments->edit($context, $comment, $request->body(), $version);
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }

        return new JsonResponse(['data' => ['id' => $comment, 'version' => $version + 1]]);
    }

    public function destroy(string $slug, string $comment, WorkspaceContext $context, Comments $comments): JsonResponse
    {
        $undo = $comments->delete($context, $comment);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    public function pin(string $slug, string $comment, WorkspaceContext $context, Comments $comments): JsonResponse
    {
        $comments->pin($context, $comment, true);

        return new JsonResponse(['data' => ['pinned' => true]]);
    }

    public function unpin(string $slug, string $comment, WorkspaceContext $context, Comments $comments): JsonResponse
    {
        $comments->pin($context, $comment, false);

        return new JsonResponse(['data' => ['pinned' => false]]);
    }

    public function react(Request $request, string $slug, string $comment, WorkspaceContext $context, Comments $comments): JsonResponse
    {
        $emoji = $request->input('emoji');
        $comments->react($context, $comment, is_string($emoji) ? $emoji : '', $request->isMethod('PUT'));

        return new JsonResponse(['data' => ['emoji' => $emoji, 'on' => $request->isMethod('PUT')]]);
    }
}
