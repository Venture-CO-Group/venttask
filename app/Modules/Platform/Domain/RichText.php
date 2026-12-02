<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * Formatted text (descriptions, comments) is Tiptap JSON, checked on the server against an
 * allowlist (CLAUDE.md: raw HTML is never stored or rendered). Unknown node or mark types are
 * refused; unknown attributes are dropped; links keep only an http(s) or mailto href. The client
 * renders the result node by node — never as HTML.
 */
final class RichText
{
    /** Block and inline node types, with the attributes each may carry. */
    private const NODES = [
        'doc' => [], 'paragraph' => [], 'text' => [], 'hardBreak' => [],
        'bulletList' => [], 'orderedList' => ['start'], 'listItem' => [],
        'taskList' => [], 'taskItem' => ['checked'],
        'codeBlock' => [], 'blockquote' => [],
        'mention' => ['id', 'label'],
        // M6.2 T9: a link to a task — its id and workspace only, never its title (rules 1, 2).
        'taskRef' => ['id', 'workspace'],
    ];

    /**
     * M6.6 E2: a project doc (wiki page) also takes headings (levels 2–3: the page title is the 1)
     * and a task embedded as a live card — a block with the task id and workspace only, as taskRef.
     * M7.2 (c): and an image or an attachment — a block with the file's ULID only (an image also its
     * alt text, at most 200 characters); never a URL. Without a well-formed file id it is dropped.
     */
    private const DOC_NODES = ['heading' => ['level'], 'taskCard' => ['id', 'workspace'], 'image' => ['file', 'alt'], 'fileAttachment' => ['file']];

    /** M7.2 (c): an image's alt text, at most this long. */
    public const ALT_MAX = 200;

    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    private const MARKS = ['bold', 'italic', 'strike', 'code', 'link'];

    private const MAX_DEPTH = 12;

    private const MAX_NODES = 5000;

    private const MAX_TEXT = 20000;

    private const MAX_JSON = 200_000;

    private int $nodes = 0;

    private int $chars = 0;

    /** @var list<string> */
    private array $mentions = [];

    /** @var list<string> */
    private array $taskRefs = [];

    /** @var list<string> */
    private array $lines = [];

    private string $line = '';

    /**
     * @param  list<string>|null  $allowedMentions  subs that may be mentioned (null = anyone)
     * @param  string|null  $workspaceId  task links must point into this workspace (null = keep any well-formed one)
     */
    private function __construct(private readonly ?array $allowedMentions, private readonly ?string $workspaceId, private readonly bool $document = false) {}

    /**
     * @param  array<mixed>  $document
     * @param  list<string>|null  $allowedMentions
     * @param  bool  $allowEmpty  an empty document is fine (it comes back with text '')
     * @param  string|null  $workspaceId  the workspace a task link must point into; a link elsewhere is dropped
     * @param  bool  $page  a project doc (M6.6 E2): headings and task cards are allowed too
     *
     * @throws InvalidRichText
     */
    public static function clean(array $document, ?array $allowedMentions = null, bool $allowEmpty = false, ?string $workspaceId = null, bool $page = false): CleanRichText
    {
        if (strlen((string) json_encode($document)) > self::MAX_JSON || ($document['type'] ?? null) !== 'doc') {
            throw new InvalidRichText;
        }
        $cleaner = new self($allowedMentions, $workspaceId, $page);
        $clean = $cleaner->node($document, 0) ?? throw new InvalidRichText;
        $cleaner->breakLine();
        $text = trim(implode("\n", array_filter($cleaner->lines, fn (string $l): bool => $l !== '')));
        if ($text === '' && $cleaner->mentions === [] && $cleaner->taskRefs === [] && ! $allowEmpty) {
            throw new InvalidRichText; // nothing to say
        }

        return new CleanRichText($clean, $text, array_values(array_unique($cleaner->mentions)), array_values(array_unique($cleaner->taskRefs)));
    }

    /**
     * @param  mixed  $node
     * @return array<string, mixed>|null null: a node that is dropped without a word (a task link elsewhere)
     */
    private function node($node, int $depth): ?array
    {
        if (! is_array($node) || $depth > self::MAX_DEPTH || ++$this->nodes > self::MAX_NODES) {
            throw new InvalidRichText;
        }
        $type = $node['type'] ?? null;
        if (! is_string($type) || ! array_key_exists($type, $this->document ? [...self::NODES, ...self::DOC_NODES] : self::NODES)) {
            throw new InvalidRichText;
        }

        if ($type === 'text') {
            return $this->text($node);
        }
        if ($type === 'hardBreak') {
            $this->breakLine();

            return ['type' => 'hardBreak'];
        }
        if ($type === 'mention') {
            return $this->mention($node);
        }
        if ($type === 'image' || $type === 'fileAttachment') {
            return $this->file($type, $node);
        }
        if ($type === 'taskRef' || $type === 'taskCard') {
            $ref = $this->taskRef($node);
            if ($ref !== null && $type === 'taskCard') {
                $this->breakLine();

                return ['type' => 'taskCard', 'attrs' => $ref['attrs']];
            }

            return $ref;
        }

        $out = ['type' => $type];
        $attrs = $this->attrs($type, $node['attrs'] ?? null);
        if ($attrs !== []) {
            $out['attrs'] = $attrs;
        }
        if (isset($node['content'])) {
            if (! is_array($node['content']) || ! array_is_list($node['content'])) {
                throw new InvalidRichText;
            }
            // A dropped child (a task link that may not stay) leaves no hole.
            $out['content'] = array_values(array_filter(array_map(fn ($child): ?array => $this->node($child, $depth + 1), $node['content'])));
        }
        if (in_array($type, ['paragraph', 'codeBlock', 'heading'], true)) {
            $this->breakLine();
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $node
     * @return array<string, mixed>
     */
    private function text(array $node): array
    {
        $text = $node['text'] ?? null;
        if (! is_string($text) || $text === '' || isset($node['content'])) {
            throw new InvalidRichText;
        }
        $this->chars += mb_strlen($text);
        if ($this->chars > self::MAX_TEXT) {
            throw new InvalidRichText;
        }
        foreach (explode("\n", $text) as $i => $part) {
            if ($i > 0) {
                $this->breakLine();
            }
            $this->line .= $part;
        }
        $out = ['type' => 'text', 'text' => $text];
        $marks = $this->marks($node['marks'] ?? []);
        if ($marks !== []) {
            $out['marks'] = $marks;
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $node
     * @return array<string, mixed>
     */
    private function mention(array $node): array
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $id = is_string($attrs['id'] ?? null) ? $attrs['id'] : '';
        $label = is_string($attrs['label'] ?? null) ? mb_substr($attrs['label'], 0, 120) : '';
        if ($id === '' || ($this->allowedMentions !== null && ! in_array($id, $this->allowedMentions, true))) {
            // Not someone who may be mentioned here: it stays as words, it notifies nobody.
            return $this->text(['text' => '@'.($label !== '' ? $label : '?')]);
        }
        $this->mentions[] = $id;
        $this->line .= '@'.$label;

        return ['type' => 'mention', 'attrs' => ['id' => $id, 'label' => $label]];
    }

    /**
     * M6.2 T9: an inline atom that names a task by id and workspace. A malformed one, one with
     * content, or one into another workspace is dropped: nothing about it is kept or said.
     *
     * @param  array<mixed>  $node
     * @return array<string, mixed>|null
     */
    private function taskRef(array $node): ?array
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $id = $attrs['id'] ?? null;
        $workspace = $attrs['workspace'] ?? null;
        if (isset($node['content']) || ! is_string($id) || ! is_string($workspace) || preg_match(self::ULID, $id) !== 1 || preg_match(self::ULID, $workspace) !== 1) {
            return null;
        }
        if ($this->workspaceId !== null && $workspace !== $this->workspaceId) {
            return null;
        }
        $this->taskRefs[] = $id;

        return ['type' => 'taskRef', 'attrs' => ['id' => $id, 'workspace' => $workspace]];
    }

    /**
     * M7.2 (c): an image or an attachment on a page — the file's id (and an image's alt text), nothing
     * else: a src, a name or a link the client sent is not kept. No file id, or content: dropped.
     *
     * @param  array<mixed>  $node
     * @return array<string, mixed>|null
     */
    private function file(string $type, array $node): ?array
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $file = $attrs['file'] ?? null;
        if (isset($node['content']) || ! is_string($file) || preg_match(self::ULID, $file) !== 1) {
            return null;
        }
        $this->breakLine();
        $out = ['type' => $type, 'attrs' => ['file' => $file]];
        if ($type === 'image') {
            $alt = is_string($attrs['alt'] ?? null) ? OneLine::of($attrs['alt']) : '';
            $out['attrs']['alt'] = mb_substr($alt, 0, self::ALT_MAX);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function marks(mixed $marks): array
    {
        if (! is_array($marks) || ! array_is_list($marks)) {
            throw new InvalidRichText;
        }
        $out = [];
        foreach ($marks as $mark) {
            $type = is_array($mark) ? ($mark['type'] ?? null) : null;
            if (! is_string($type) || ! in_array($type, self::MARKS, true)) {
                throw new InvalidRichText;
            }
            if ($type !== 'link') {
                $out[] = ['type' => $type];

                continue;
            }
            $href = is_array($mark['attrs'] ?? null) && is_string($mark['attrs']['href'] ?? null) ? trim($mark['attrs']['href']) : '';
            // Only web and mail links; anything else (javascript:, data:, …) loses its link.
            if (preg_match('#^(https?://|mailto:)[^\s<>"\x00-\x1f]+$#i', $href) === 1 && strlen($href) <= 2048) {
                $out[] = ['type' => 'link', 'attrs' => ['href' => $href]];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function attrs(string $type, mixed $attrs): array
    {
        if (! is_array($attrs)) {
            return [];
        }
        $out = [];
        foreach ([...self::NODES, ...self::DOC_NODES][$type] as $name) {
            $value = $attrs[$name] ?? null;
            if ($name === 'checked' && is_bool($value)) {
                $out[$name] = $value;
            } elseif ($name === 'level' && is_int($value)) {
                $out[$name] = max(2, min(3, $value));
            } elseif ($name === 'start' && is_int($value) && $value >= 0 && $value < 100000 && $value !== 1) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    private function breakLine(): void
    {
        $this->lines[] = trim($this->line);
        $this->line = '';
    }
}
