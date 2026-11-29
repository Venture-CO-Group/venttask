<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.2 T9 (Figma 139:20343 dev note 2): a description or a comment linked other tasks. Each newly
 * linked task the author may see gets one "Mentioned in …" line; the timeline shows it only to
 * viewers who may see the source task.
 */
interface TaskLinks
{
    /** @param  list<string>  $taskIds  the linked task ids (taskRef nodes) of the source's text */
    public function note(WorkspaceContext $context, string $sourceTaskId, array $taskIds): void;
}
