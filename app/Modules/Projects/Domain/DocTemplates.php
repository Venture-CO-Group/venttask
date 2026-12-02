<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

/**
 * M7.2 (b), Figma 167:26654 dev note 1: the built-in doc templates as data — each a list of blocks
 * whose words are message keys (lang/{locale}/msgdocs.json → doctemplates.*), written into the new
 * page in its creator's language. h = a heading (level 2), p = a paragraph, li = bullet items,
 * todo = checklist items.
 */
final class DocTemplates
{
    /** @var array<string, list<array{0: string, 1: string|list<string>}>> */
    private const TEMPLATES = [
        'meeting_notes' => [
            ['h', 'attendees'], ['p', 'attendeesHint'],
            ['h', 'agenda'], ['li', ['topic1', 'topic2']],
            ['h', 'decisions'], ['p', 'decisionsHint'],
            ['h', 'actions'], ['todo', ['actionHint']],
        ],
        'project_brief' => [
            ['h', 'goal'], ['p', 'goalHint'],
            ['h', 'background'], ['p', 'backgroundHint'],
            ['h', 'scope'], ['li', ['inScope', 'outOfScope']],
            ['h', 'timeline'], ['p', 'timelineHint'],
            ['h', 'people'], ['p', 'peopleHint'],
        ],
        'retro' => [
            ['h', 'wentWell'], ['li', ['itemHint']],
            ['h', 'toImprove'], ['li', ['itemHint']],
            ['h', 'toTry'], ['li', ['itemHint']],
            ['h', 'actions'], ['todo', ['actionHint']],
        ],
        'spec' => [
            ['h', 'summary'], ['p', 'summaryHint'],
            ['h', 'problem'], ['p', 'problemHint'],
            ['h', 'proposal'], ['p', 'proposalHint'],
            ['h', 'requirements'], ['li', ['requirement1', 'requirement2']],
            ['h', 'openQuestions'], ['li', ['itemHint']],
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TEMPLATES);
    }

    public static function exists(string $key): bool
    {
        return isset(self::TEMPLATES[$key]);
    }

    /**
     * The page body, its words given by $text (a message key → the words in one language).
     *
     * @param  callable(string): string  $text
     * @return array<string, mixed>
     */
    public static function body(string $key, callable $text): array
    {
        $word = fn (string $k): array => [['type' => 'text', 'text' => $text("msgdocs.doctemplates.blocks.{$k}")]];
        $content = [];
        foreach (self::TEMPLATES[$key] ?? [] as [$kind, $keys]) {
            $content[] = match ($kind) {
                'h' => ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => $word((string) $keys)],
                'p' => ['type' => 'paragraph', 'content' => $word((string) $keys)],
                'li' => ['type' => 'bulletList', 'content' => array_map(fn (string $k): array => ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => $word($k)]]], (array) $keys)],
                default => ['type' => 'taskList', 'content' => array_map(fn (string $k): array => ['type' => 'taskItem', 'attrs' => ['checked' => false], 'content' => [['type' => 'paragraph', 'content' => $word($k)]]], (array) $keys)],
            };
        }

        return ['type' => 'doc', 'content' => $content];
    }
}
