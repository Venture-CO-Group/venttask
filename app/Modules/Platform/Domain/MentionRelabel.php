<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * spec 18 (H33, M5 security review S2): after an erasure, the person's name leaves the documents
 * that mention them — every mention node of $sub gets $label, and the plain text is rebuilt.
 */
final class MentionRelabel
{
    /**
     * @param  array<string, mixed>  $document  a Tiptap JSON document
     * @return array{0: array<string, mixed>, 1: string, 2: bool} [document, plain text, changed]
     */
    public static function apply(array $document, string $sub, string $label, bool $page = false): array
    {
        $changed = false;
        $walk = function (array $node) use (&$walk, $sub, $label, &$changed): array {
            if (($node['type'] ?? null) === 'mention' && is_array($node['attrs'] ?? null) && ($node['attrs']['id'] ?? null) === $sub) {
                $node['attrs']['label'] = $label;
                $changed = true;
            }
            if (is_array($node['content'] ?? null)) {
                $node['content'] = array_map(fn ($child) => is_array($child) ? $walk($child) : $child, $node['content']);
            }

            return $node;
        };
        $document = $walk($document);
        $clean = RichText::clean($document, null, true, null, $page);

        return [$clean->document, $clean->text, $changed];
    }
}
