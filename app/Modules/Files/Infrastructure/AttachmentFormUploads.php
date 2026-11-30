<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure;

use App\Modules\Files\Application\Actions\Attachments;
use App\Modules\Files\Domain\Contracts\FormUploads;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** FormUploads through the Attachments action (its form-upload rules). */
final class AttachmentFormUploads implements FormUploads
{
    public function __construct(private readonly Attachments $attachments) {}

    public function start(WorkspaceContext $context, string $taskId, string $formId, array $file): array
    {
        return $this->attachments->startForForm($context, $taskId, $formId, $file);
    }

    public function complete(WorkspaceContext $context, string $taskId, string $fileId): void
    {
        $this->attachments->completeForForm($context, $taskId, $fileId);
    }
}
