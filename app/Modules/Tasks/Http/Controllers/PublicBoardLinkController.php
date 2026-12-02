<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Tasks\Application\Actions\ManagePublicBoardLinks;
use App\Modules\Tasks\Application\Queries\PublicBoardLinks;
use App\Modules\Tasks\Http\Requests\PublicBoardOptionsRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M7.9 (Figma 167:26634 dev notes 1–3): a project's public board link, for its admin. Thin — the
 * rules live in ManagePublicBoardLinks. The project is looked up (404 / 403) before any body is read.
 * The answer carries the link (a secret): never cached.
 */
final class PublicBoardLinkController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function show(string $slug, string $project, WorkspaceContext $context, PublicBoardLinks $links): JsonResponse
    {
        $data = $links->state($context, $project);

        return new JsonResponse(['data' => $data], 200, [...self::NO_STORE, ...self::etag($data)]);
    }

    public function store(string $slug, string $project, WorkspaceContext $context, ManagePublicBoardLinks $manage): JsonResponse
    {
        $result = $manage->enable($context, $project);

        return new JsonResponse(['data' => $result['data']], $result['created'] ? 201 : 200, [...self::NO_STORE, ...self::etag($result['data'])]);
    }

    public function regenerate(string $slug, string $project, WorkspaceContext $context, ManagePublicBoardLinks $manage): JsonResponse
    {
        $result = $manage->regenerate($context, $project);

        return new JsonResponse(['data' => $result['data'], 'undo_token' => $result['undo']->token, 'undo_expires_at' => $result['undo']->expiresAt->format(DATE_ATOM)], 200, [...self::NO_STORE, ...self::etag($result['data'])]);
    }

    public function update(Request $request, string $slug, string $project, WorkspaceContext $context, PublicBoardLinks $links, ManagePublicBoardLinks $manage): JsonResponse
    {
        $links->requireManager($context, $project);
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        /** @var array{show_assignees?: bool, show_due?: bool, show_labels?: bool} $changes */
        $changes = app(PublicBoardOptionsRequest::class)->validated();
        $data = $manage->update($context, $project, $version, $changes);

        return new JsonResponse(['data' => $data], 200, [...self::NO_STORE, ...self::etag($data)]);
    }

    public function destroy(string $slug, string $project, WorkspaceContext $context, ManagePublicBoardLinks $manage): JsonResponse
    {
        $result = $manage->disable($context, $project);

        return new JsonResponse(['data' => $result['data'], 'undo_token' => $result['undo']->token, 'undo_expires_at' => $result['undo']->expiresAt->format(DATE_ATOM)], 200, self::NO_STORE);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private static function etag(array $data): array
    {
        $link = $data['link'] ?? null;

        return is_array($link) ? ['ETag' => '"'.$link['version'].'"'] : [];
    }
}
