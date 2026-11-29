<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Files\Infrastructure\S3Settings;

/**
 * Whether attachments can be uploaded on this box (M6.0 B10): not with FILE_STORAGE_DRIVER=off, and not
 * with the s3 driver while its FILES_S3_* config is incomplete. The panel shows the "not available"
 * state from this before anyone tries; the upload is refused (503 files_unavailable) on the same rule.
 */
final class FileStorageStatus
{
    public function available(): bool
    {
        return match (config('venttask.drivers.file_storage')) {
            'fake' => true,
            's3' => $this->missing() === [],
            default => false,
        };
    }

    /** @return list<string> the FILES_S3_* names the s3 driver still needs */
    public function missing(): array
    {
        return S3Settings::missing((array) config('venttask.files.s3'));
    }
}
