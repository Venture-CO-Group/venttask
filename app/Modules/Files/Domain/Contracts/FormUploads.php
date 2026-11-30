<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

use App\Modules\Files\Domain\PresignedUpload;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.6 E3: files sent with a public form go the one Files way — a presigned PUT, then the arrival
 * check and the ventSec scan. The caller (Tasks) runs as the form's system actor in its workspace.
 */
interface FormUploads
{
    /**
     * @param  array{name: mixed, mime: mixed, bytes: mixed}  $file
     * @return array{0: string, 1: PresignedUpload} the file id and where its bytes go
     */
    public function start(WorkspaceContext $context, string $taskId, string $formId, array $file): array;

    /** The PUT is done: check it, then scan (404 for a file that is not this task's form upload). */
    public function complete(WorkspaceContext $context, string $taskId, string $fileId): void;
}
