<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Infrastructure;

use App\Modules\Collaboration\Application\Actions\Comments;
use App\Modules\Collaboration\Domain\Contracts\AssistantComments;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.12: the summary becomes Tiptap JSON of plain text nodes only — a paragraph per heading, a bullet
 * list per section — and goes through Comments::post (RichText allowlist, policy, audit, followers),
 * marked AI-assisted. A text node carries no marks: a URL in it stays words, never a link.
 */
final class ActionAssistantComments implements AssistantComments
{
    public function __construct(private readonly Comments $comments) {}

    public function insert(WorkspaceContext $context, string $taskId, array $sections): string
    {
        $content = [];
        foreach ($sections as $section) {
            if ($section['lines'] === []) {
                continue;
            }
            if (isset($section['heading']) && $section['heading'] !== '') {
                $content[] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $section['heading']]]];
            }
            $content[] = ['type' => 'bulletList', 'content' => array_map(
                fn (string $line): array => ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]]]],
                $section['lines'],
            )];
        }

        return $this->comments->post($context, $taskId, ['type' => 'doc', 'content' => $content], aiAssisted: true);
    }
}
