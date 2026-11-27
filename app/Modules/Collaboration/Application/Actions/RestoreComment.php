<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a comment (rule 4): it comes back where it was, pinned if it was. */
final class RestoreComment implements Undoable
{
    public function __construct(private readonly Comments $comments) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->comments->restore($context, [
            'comment_id' => (string) $payload['comment_id'],
            'pinned_at' => isset($payload['pinned_at']) ? (string) $payload['pinned_at'] : null,
            'pinned_by' => isset($payload['pinned_by']) ? (string) $payload['pinned_by'] : null,
        ]);
    }
}
