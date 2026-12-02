<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Http\Controllers;

use App\Modules\Collaboration\Application\Actions\ProjectDocs;
use App\Modules\Collaboration\Application\Queries\DocPages;
use App\Modules\Collaboration\Http\Requests\DocRequest;
use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M6.6 E2 (Figma 144:23628): a project's wiki. Thin — the rules live in ProjectDocs. Visibility is
 * asked before the body is validated or If-Match is read: an unseen page is 404, whatever was sent.
 */
final class DocController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function index(string $slug, string $project, WorkspaceContext $context, DocPages $pages): JsonResponse
    {
        return new JsonResponse($pages->tree($context, $project), 200, self::NO_STORE);
    }

    public function store(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, ProjectDocs $docs): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound;
        }
        $input = $request->validate(DocRequest::create());
        $parent = $input['parent_id'] ?? null;
        $template = $input['template'] ?? null;

        return new JsonResponse(['data' => $docs->create($context, $project, trim((string) $input['title']), is_string($parent) ? $parent : null, is_string($template) ? $template : null, app()->getLocale())], 201);
    }

    public function show(string $slug, string $doc, WorkspaceContext $context, DocPages $pages): JsonResponse
    {
        $page = $pages->one($context, $doc);

        return new JsonResponse(['data' => $page], 200, [...self::NO_STORE, 'ETag' => '"'.$page['version'].'"']);
    }

    public function update(Request $request, string $slug, string $doc, WorkspaceContext $context, DocPages $pages, ProjectDocs $docs): JsonResponse
    {
        $pages->visible($context, $doc);
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $input = $request->validate(DocRequest::save());
        $changes = array_filter(['title' => isset($input['title']) ? trim((string) $input['title']) : null, 'body' => isset($input['body']) ? (array) $request->input('body') : null], fn ($v): bool => $v !== null);
        try {
            $page = $docs->save($context, $doc, $version, $changes);
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }

        return new JsonResponse(['data' => $page], 200, ['ETag' => '"'.$page['version'].'"']);
    }

    public function move(Request $request, string $slug, string $doc, WorkspaceContext $context, DocPages $pages, ProjectDocs $docs): JsonResponse
    {
        $pages->visible($context, $doc);
        $input = $request->validate(DocRequest::move());
        $parent = $input['parent_id'] ?? null;
        // M6.10: If-Match is optional here (the /v1 move took none) — when sent, a stale one is 409.
        $ifMatch = $request->header('If-Match');
        $docs->move($context, $doc, is_string($parent) ? $parent : null, (int) $input['position'], is_string($ifMatch) && $ifMatch !== '' ? IfMatchRequired::versionFrom($ifMatch) : null);

        return new JsonResponse(['data' => ['id' => $doc]]);
    }

    /** M6.10 (extra 8): a copy of the page (with its subpages) right after it. */
    public function duplicate(Request $request, string $slug, string $doc, WorkspaceContext $context, DocPages $pages, ProjectDocs $docs): JsonResponse
    {
        $pages->visible($context, $doc);
        $input = $request->validate(DocRequest::duplicate());

        return new JsonResponse(['data' => $docs->duplicate($context, $doc, trim((string) $input['title']))], 201);
    }

    public function destroy(string $slug, string $doc, WorkspaceContext $context, ProjectDocs $docs): JsonResponse
    {
        $undo = $docs->delete($context, $doc);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    /** M6.13 (H57 7): the project's doc trash — pages deleted in the last 30 days. */
    public function trash(string $slug, string $project, WorkspaceContext $context, DocPages $pages): JsonResponse
    {
        return new JsonResponse($pages->trash($context, $project), 200, self::NO_STORE);
    }

    /** M6.13 (H57 7): a page back from the trash, with the subpages deleted together with it. */
    public function untrash(string $slug, string $doc, WorkspaceContext $context, ProjectDocs $docs): JsonResponse
    {
        return new JsonResponse(['data' => $docs->restoreFromTrash($context, $doc)]);
    }

    public function versions(string $slug, string $doc, WorkspaceContext $context, DocPages $pages): JsonResponse
    {
        return new JsonResponse(['data' => $pages->versions($context, $doc)], 200, self::NO_STORE);
    }

    public function version(string $slug, string $doc, string $version, WorkspaceContext $context, DocPages $pages): JsonResponse
    {
        return new JsonResponse(['data' => $pages->version($context, $doc, $version)], 200, self::NO_STORE);
    }

    public function restore(Request $request, string $slug, string $doc, string $version, WorkspaceContext $context, DocPages $pages, ProjectDocs $docs): JsonResponse
    {
        $pages->visible($context, $doc);
        $result = $docs->restoreVersion($context, $doc, $version, IfMatchRequired::versionFrom($request->header('If-Match')));

        return new JsonResponse([
            'data' => $result['page'],
            'undo_token' => $result['undo']->token,
            'undo_expires_at' => $result['undo']->expiresAt->format(DATE_ATOM),
        ]);
    }
}
