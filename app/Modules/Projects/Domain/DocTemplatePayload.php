<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\RichText;

/**
 * M7.2 (b): what a doc template holds — a page's title and its body (allowlisted Tiptap JSON, page
 * mode) — and nothing that points at a file or a person: images and attachments are taken out (a
 * template carries no file; Figma 167:26654 dev note 2), an @mention becomes a bare "@" (neither
 * the person's sub nor their name is kept in a template — nothing of an erased account stays in one).
 */
final class DocTemplatePayload
{
    public const NAME_MAX = 60;

    public const TITLE_MAX = 200;

    /**
     * @param  array<mixed>  $body
     * @return array{v: int, title: string, body: array<string, mixed>}
     *
     * @throws TemplateRefused
     */
    public static function normalize(string $title, array $body, ?string $workspaceId): array
    {
        try {
            $clean = RichText::clean(self::withoutFiles($body), [], true, $workspaceId, page: true);
        } catch (InvalidRichText) {
            throw TemplateRefused::invalid();
        }

        return ['v' => TemplatePayload::VERSION, 'title' => mb_substr(trim($title), 0, self::TITLE_MAX), 'body' => $clean->document];
    }

    /**
     * @param  array<mixed>  $payload  a stored doc template's payload
     * @return array{title: string, body: array<string, mixed>}
     */
    public static function content(array $payload, ?string $workspaceId): array
    {
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : ['type' => 'doc', 'content' => [['type' => 'paragraph']]];
        $normal = self::normalize(is_string($payload['title'] ?? null) ? $payload['title'] : '', $body, $workspaceId);

        return ['title' => $normal['title'], 'body' => $normal['body']];
    }

    /**
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    private static function withoutFiles(array $node): array
    {
        if (is_array($node['content'] ?? null) && array_is_list($node['content'])) {
            $node['content'] = array_values(array_map(
                fn ($child) => is_array($child) && ($child['type'] ?? null) === 'mention' ? ['type' => 'text', 'text' => '@'] : (is_array($child) ? self::withoutFiles($child) : $child),
                array_filter($node['content'], fn ($child): bool => ! (is_array($child) && in_array($child['type'] ?? null, ['image', 'fileAttachment'], true))),
            ));
        }

        return $node;
    }
}
