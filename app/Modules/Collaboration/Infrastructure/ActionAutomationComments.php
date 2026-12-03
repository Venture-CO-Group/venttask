<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Infrastructure;

use App\Modules\Collaboration\Application\Actions\Comments;
use App\Modules\Collaboration\Domain\Contracts\AutomationComments;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** AutomationComments through Comments::post — each line of the text a paragraph of plain text. */
final class ActionAutomationComments implements AutomationComments
{
    public function __construct(private readonly Comments $comments) {}

    public function post(WorkspaceContext $context, string $taskId, string $text): string
    {
        $paragraphs = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $paragraphs[] = trim($line) === '' ? ['type' => 'paragraph'] : ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]];
        }

        return $this->comments->post($context, $taskId, ['type' => 'doc', 'content' => $paragraphs]);
    }
}
