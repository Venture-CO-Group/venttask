<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

use App\Modules\Files\Domain\PresignedUpload;

interface FileStorage
{
    public function presignUpload(string $key, string $mimeType, int $bytes): PresignedUpload;

    public function exists(string $key): bool;

    public function presignDownload(string $key, string $downloadName, int $ttlSeconds): string;

    public function delete(string $key): void;

    public function copy(string $fromKey, string $toKey): void;
}
