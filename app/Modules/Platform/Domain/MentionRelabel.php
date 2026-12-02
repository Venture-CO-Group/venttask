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

    /**
     * M7.13 (ADR-0026): a description leaving its workspace. Every @-mention becomes plain words —
     * "@Name" for someone the reader there may know ($keepName), a bare "@" for anyone else — and a
     * task link or task card becomes "#": no person's id, no task's id and no unknown name is kept.
     *
     * @param  array<string, mixed>  $document  a Tiptap JSON document
     * @param  (callable(string): bool)|null  $keepName  whether the mentioned account's label may stay;
     *                                                   null: mentions stay as they are (only links go)
     * @param  string|null  $appHost  this app's host: a link mark into it (or a relative one) names a
     *                                workspace and a task — the mark goes, its words stay
     * @return array<string, mixed>
     */
    public static function toPlainText(array $document, ?callable $keepName, ?string $appHost = null): array
    {
        $walk = function (array $node) use (&$walk, $keepName, $appHost): array {
            $type = $node['type'] ?? null;
            if ($type === 'text' && is_array($node['marks'] ?? null)) {
                $marks = array_values(array_filter($node['marks'], fn ($mark): bool => ! (is_array($mark) && ($mark['type'] ?? null) === 'link' && self::internal($mark, $appHost))));
                if ($marks === []) {
                    unset($node['marks']);
                } else {
                    $node['marks'] = $marks;
                }
            }
            if ($type === 'mention' && $keepName !== null) {
                $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
                $id = is_string($attrs['id'] ?? null) ? $attrs['id'] : '';
                $label = is_string($attrs['label'] ?? null) ? $attrs['label'] : '';

                return ['type' => 'text', 'text' => '@'.($id !== '' && $label !== '' && $keepName($id) ? $label : '')];
            }
            if ($type === 'taskRef') {
                return ['type' => 'text', 'text' => '#'];
            }
            if ($type === 'taskCard') {
                return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '#']]];
            }
            if (is_array($node['content'] ?? null)) {
                $node['content'] = self::mergeText(array_map(fn ($child) => is_array($child) ? $walk($child) : $child, $node['content']));
            }

            return $node;
        };

        return $walk($document);
    }

    /**
     * A link into this app (its host, any subdomain of it, or a relative path) — or one that cannot be
     * read, which is treated the same (when in doubt, the mark goes).
     *
     * @param  array<mixed>  $mark
     */
    private static function internal(array $mark, ?string $appHost): bool
    {
        $href = is_array($mark['attrs'] ?? null) && is_string($mark['attrs']['href'] ?? null) ? trim($mark['attrs']['href']) : '';
        $parts = parse_url($href);
        if ($href === '' || $parts === false) {
            return true;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return true;
        }
        $own = strtolower((string) $appHost);

        return $own !== '' && ($host === $own || str_ends_with($host, '.'.$own));
    }

    /**
     * Neighbouring text nodes with the same marks become one (as the editor would keep them).
     *
     * @param  array<int, mixed>  $nodes
     * @return list<mixed>
     */
    private static function mergeText(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $last = $out === [] ? null : $out[array_key_last($out)];
            if (is_array($node) && is_array($last) && ($node['type'] ?? null) === 'text' && ($last['type'] ?? null) === 'text'
                && ($node['marks'] ?? null) === ($last['marks'] ?? null) && is_string($node['text'] ?? null) && is_string($last['text'] ?? null)) {
                $out[array_key_last($out)]['text'] = $last['text'].$node['text'];

                continue;
            }
            $out[] = $node;
        }

        return $out;
    }
}
