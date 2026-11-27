<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of removing a file (rule 4). */
final class RestoreFile implements Undoable
{
    public function __construct(private readonly Attachments $attachments) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->attachments->restore($context, (string) $payload['file_id']);
    }
}
