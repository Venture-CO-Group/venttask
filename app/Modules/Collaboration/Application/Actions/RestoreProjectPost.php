<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** M6.6 E1: the Undo of deleting a post or a reply (rule 4) — it comes back where it was. */
final class RestoreProjectPost implements Undoable
{
    public function __construct(private readonly ProjectPosts $posts) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->posts->restore($context, (string) $payload['post_id'], isset($payload['reply_id']) ? (string) $payload['reply_id'] : null);
    }
}
