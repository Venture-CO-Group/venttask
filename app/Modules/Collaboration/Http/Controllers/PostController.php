<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Http\Controllers;

use App\Modules\Collaboration\Application\Actions\ProjectPosts;
use App\Modules\Collaboration\Application\Queries\PostFeed;
use App\Modules\Collaboration\Http\Requests\CommentRequest;
use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M6.6 E1 (Figma 144:23287): a project's Messages. Thin — every rule lives in ProjectPosts. */
final class PostController
{
    public function index(Request $request, string $slug, string $project, WorkspaceContext $context, PostFeed $feed): JsonResponse
    {
        $cursor = $request->query('cursor');

        return new JsonResponse($feed->handle($context, $project, is_string($cursor) ? $cursor : null), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function store(CommentRequest $request, string $slug, string $project, WorkspaceContext $context, ProjectPosts $posts, ProjectAccess $access): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound;
        }
        $id = $this->rich(fn () => $posts->post($context, $project, $request->body()));

        return new JsonResponse(['data' => $this->one($context, $project, (string) $id, app(PostFeed::class))], 201);
    }

    public function update(CommentRequest $request, string $slug, string $post, WorkspaceContext $context, ProjectPosts $posts, PostFeed $feed): JsonResponse
    {
        $feed->ensureVisible($context, $post);
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $this->rich(fn () => $posts->edit($context, $post, $request->body(), $version));

        return new JsonResponse(['data' => ['id' => $post, 'version' => $version + 1, 'edited' => true]]);
    }

    public function destroy(string $slug, string $post, WorkspaceContext $context, ProjectPosts $posts): JsonResponse
    {
        return self::undo($posts->delete($context, $post));
    }

    public function pin(Request $request, string $slug, string $post, WorkspaceContext $context, ProjectPosts $posts): JsonResponse
    {
        $posts->pin($context, $post, $request->isMethod('PUT'));

        return new JsonResponse(['data' => ['pinned' => $request->isMethod('PUT')]]);
    }

    public function react(Request $request, string $slug, string $post, WorkspaceContext $context, ProjectPosts $posts): JsonResponse
    {
        $emoji = $request->input('emoji');
        $posts->react($context, $post, is_string($emoji) ? $emoji : '', $request->isMethod('PUT'));

        return new JsonResponse(['data' => ['emoji' => $emoji, 'on' => $request->isMethod('PUT')]]);
    }

    public function reply(CommentRequest $request, string $slug, string $post, WorkspaceContext $context, ProjectPosts $posts, PostFeed $feed): JsonResponse
    {
        $feed->ensureVisible($context, $post);
        $id = $this->rich(fn () => $posts->reply($context, $post, $request->body()));

        return new JsonResponse(['data' => ['id' => $id]], 201);
    }

    public function updateReply(CommentRequest $request, string $slug, string $reply, WorkspaceContext $context, ProjectPosts $posts, PostFeed $feed): JsonResponse
    {
        $feed->ensureVisible($context, $reply, reply: true);
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $this->rich(fn () => $posts->editReply($context, $reply, $request->body(), $version));

        return new JsonResponse(['data' => ['id' => $reply, 'version' => $version + 1]]);
    }

    public function destroyReply(string $slug, string $reply, WorkspaceContext $context, ProjectPosts $posts): JsonResponse
    {
        return self::undo($posts->deleteReply($context, $reply));
    }

    /** @return array<string, mixed> the new post as the feed shows it */
    private function one(WorkspaceContext $context, string $project, string $id, PostFeed $feed): array
    {
        foreach ($feed->handle($context, $project)['data'] as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        return ['id' => $id];
    }

    private function rich(callable $run): mixed
    {
        try {
            return $run();
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }
    }

    private static function undo(IssuedUndo $undo): JsonResponse
    {
        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}
