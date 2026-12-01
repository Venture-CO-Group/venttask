<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.10 extra 3 (Figma 156:26171): "Duplicate project…" with "Comments & attachments" — a task's
 * live comments copied onto its copy, in order, each under its author and time, marked as a copy.
 * Quiet: no notification, no mention, no activity row. Attachments are not copied (a file belongs
 * to exactly one task in the Files module — the M6.2 decision).
 */
interface CommentCopies
{
    /**
     * @param  array<string, string>  $taskMap  source task id → its copy
     * @return int how many comments were copied
     */
    public function copy(WorkspaceContext $context, array $taskMap): int;
}
