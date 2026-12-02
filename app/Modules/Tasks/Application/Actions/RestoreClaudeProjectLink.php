<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of unlinking a Claude project (M7.14, rule 4): the edit right is checked again. */
final class RestoreClaudeProjectLink implements Undoable
{
    public function __construct(private readonly ClaudeProjectLinks $links) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $label = $payload['label'] ?? null;
        $this->links->restore($context, (string) $payload['subject_type'], (string) $payload['subject_id'], (string) $payload['url'], is_string($label) ? $label : null);
    }
}
