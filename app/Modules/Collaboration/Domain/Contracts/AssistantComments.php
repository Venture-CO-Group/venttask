<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.12 (ADR-0025): "Insert as comment" for an AI summary — through the existing comment Action, in
 * the person's own name (the same policy: commenters and up), marked "AI-assisted". The body is plain
 * text lines only: no mention (so no notification beyond the usual comment one), no link, no task link.
 */
interface AssistantComments
{
    /**
     * @param  list<array{heading?: string, lines: list<string>}>  $sections  each a heading (optional) and its bullet lines
     * @return string the new comment's id
     */
    public function insert(WorkspaceContext $context, string $taskId, array $sections): string;
}
