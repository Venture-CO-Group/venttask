<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * A comment brought in by an import (spec 11.3): its original author and time kept, marked as
 * imported. An author who is not a member here shows under the original name as an external
 * author — never as someone else. No notification, no mention.
 */
interface CommentImports
{
    public function add(WorkspaceContext $context, string $taskId, ?string $authorSub, string $authorName, string $text, ?string $createdAt, string $source): ?string;

    /**
     * Undo of a run: its comments go (deleted, like a deletion in the UI).
     *
     * @param  list<string>  $commentIds
     */
    public function remove(WorkspaceContext $context, array $commentIds): void;
}
