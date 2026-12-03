<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.8 (ADR-0022): an automation rule's "Add comment" — plain text only, posted through the person's
 * own Comments action (role check, allowlisted Tiptap JSON, audit, outbox); never raw HTML.
 */
interface AutomationComments
{
    /** @return string the new comment's id */
    public function post(WorkspaceContext $context, string $taskId, string $text): string;
}
