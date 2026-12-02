<?php

declare(strict_types=1);

namespace App\Modules\Files\Http\Controllers;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Files\Application\Actions\Attachments;
use App\Modules\Files\Application\Queries\DocFiles;
use App\Modules\Files\Application\Queries\FileStorageStatus;
use App\Modules\Files\Application\Queries\TaskDriveLinks;
use App\Modules\Files\Application\Queries\TaskFiles;
use App\Modules\Files\Http\Requests\StartUploadRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Files on a task (spec 9). Thin: the rules live in Attachments. The bytes never pass here. */
final class FileController
{
    public function index(string $slug, string $task, WorkspaceContext $context, TaskFiles $files, FileStorageStatus $storage, TaskDriveLinks $drive): JsonResponse
    {
        // M6.0 B10: whether uploads work here, so the panel can say so before anyone tries.
        // M6.8 G1: the task's Drive links come along, and whether "Link from Google Drive" is offered.
        return new JsonResponse([
            'data' => $files->handle($context, $task),
            'drive_links' => $drive->handle($context, $task),
            'meta' => ['uploads_available' => $storage->available(), 'drive' => $drive->meta($context)],
        ]);
    }

    public function store(StartUploadRequest $request, string $slug, string $task, WorkspaceContext $context, Attachments $attachments): JsonResponse
    {
        [$id, $upload] = $attachments->start($context, $task, $request->upload());

        return new JsonResponse([
            'data' => ['id' => $id],
            'upload' => ['url' => $upload->url, 'method' => 'PUT', 'headers' => $upload->headers, 'expires_at' => $upload->expiresAt->format(DATE_ATOM)],
        ], 201);
    }

    /** M6.10 (extra 1): a file for the person's own project post. */
    public function storeForPost(StartUploadRequest $request, string $slug, string $post, WorkspaceContext $context, Attachments $attachments): JsonResponse
    {
        [$id, $upload] = $attachments->startForPost($context, $post, $request->upload());

        return new JsonResponse([
            'data' => ['id' => $id],
            'upload' => ['url' => $upload->url, 'method' => 'PUT', 'headers' => $upload->headers, 'expires_at' => $upload->expiresAt->format(DATE_ATOM)],
        ], 201);
    }

    /** M7.2 (c): a file for a project doc (an image or an attachment on the page). */
    public function storeForDoc(StartUploadRequest $request, string $slug, string $doc, WorkspaceContext $context, Attachments $attachments): JsonResponse
    {
        [$id, $upload] = $attachments->startForDoc($context, $doc, $request->upload());

        return new JsonResponse([
            'data' => ['id' => $id],
            'upload' => ['url' => $upload->url, 'method' => 'PUT', 'headers' => $upload->headers, 'expires_at' => $upload->expiresAt->format(DATE_ATOM)],
        ], 201);
    }

    /** M7.2 (c): the states of the files a page refers to (`?ids=a,b,c`, at most 50). */
    public function docFiles(Request $request, string $slug, string $doc, WorkspaceContext $context, DocFiles $files, FileStorageStatus $storage): JsonResponse
    {
        $ids = $request->query('ids');
        $list = is_string($ids) ? array_map('trim', explode(',', $ids)) : [];

        return new JsonResponse([
            'data' => $files->resolve($context, $doc, $list),
            'meta' => ['uploads_available' => $storage->available()],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function complete(string $slug, string $file, WorkspaceContext $context, Attachments $attachments, ProfileNames $names): JsonResponse
    {
        $row = $attachments->complete($context, $file);

        return new JsonResponse(['data' => TaskFiles::view($row, $names->of([(string) $row->uploaded_by])[(string) $row->uploaded_by] ?? '', true)]);
    }

    public function download(string $slug, string $file, WorkspaceContext $context, Attachments $attachments): JsonResponse
    {
        return new JsonResponse(['url' => $attachments->downloadUrl($context, $file)], 200, ['Cache-Control' => 'no-store']);
    }

    public function preview(string $slug, string $file, WorkspaceContext $context, Attachments $attachments): JsonResponse
    {
        return new JsonResponse(['url' => $attachments->previewUrl($context, $file)], 200, ['Cache-Control' => 'no-store']);
    }

    public function destroy(string $slug, string $file, WorkspaceContext $context, Attachments $attachments): JsonResponse
    {
        $undo = $attachments->remove($context, $file);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}
