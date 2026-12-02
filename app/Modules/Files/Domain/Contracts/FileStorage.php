<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

use App\Modules\Files\Domain\PresignedUpload;

/**
 * Where file bytes live (ADR-0006): Wasabi EU in v1, a fake in tests, ventVault later. The app
 * never proxies a file — browsers upload and download through presigned URLs that name one object
 * and live five minutes; a download is always an attachment.
 */
interface FileStorage
{
    /** A presigned PUT for exactly this object, type and size. */
    public function presignUpload(string $key, string $mimeType, int $bytes): PresignedUpload;

    public function exists(string $key): bool;

    /** @return array{bytes: int, mime: string}|null what is stored under the key, null if nothing */
    public function stat(string $key): ?array;

    /** A presigned GET that always downloads (Content-Disposition: attachment) under $downloadName. */
    public function presignDownload(string $key, string $downloadName, int $ttlSeconds): string;

    /** A presigned GET shown inline — only for our own re-encoded thumbnails. */
    public function presignPreview(string $key, int $ttlSeconds): string;

    /** Server-side read, for scanning and thumbnails (never handed to a browser). */
    public function get(string $key): string;

    public function put(string $key, string $contents, string $mimeType): void;

    public function delete(string $key): void;

    /**
     * M6.12: every object of one workspace ("{workspace ULID}/…") — the purge of a deleted workspace
     * (spec 18: after the 30-day export window, erased from Wasabi too). Idempotent; any other prefix
     * is refused, so a slip can never empty the bucket.
     */
    public function deleteWorkspace(string $workspaceId): void;

    public function copy(string $fromKey, string $toKey): void;
}
