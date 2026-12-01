<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\RichText;

/**
 * M6.5 T6: the snapshot a template keeps (project_templates.payload, version 1). Every payload —
 * a fresh snapshot, a built-in starter, one read back from the database — goes through normalize():
 * the shape is rebuilt from known keys only, texts are cut to their columns, and descriptions are
 * checked against the Tiptap allowlist again (on save AND on apply: a stored payload is never
 * trusted). People are never part of a template: mentions become plain words, and there is no
 * assignee, comment, attachment or time anywhere in the shape.
 *
 * Shape (dates are whole-day offsets from the anchor — the project start, or "today" for a task):
 *   project: {v, default_view?, card_defaults?, labels[], fields[], sections[{name, done, wip_limit, tasks[node]}], loose[node]}
 *   task:    {v, labels[], fields[], task: node}
 *   node:    {title, type, priority, description?, start?, due?, due_time?, estimate?, labels[], values[], subtasks[node]}
 *   field:   {ref, name, type, show_on_cards, options[{name, color}]}
 *   value:   {field: ref, text? | number? | date?(offset) | bool? | options?[]}
 */
final class TemplatePayload
{
    public const VERSION = 1;

    /** At most this many tasks (and subtasks) in one template — like a duplicate (M6.2). */
    public const MAX_TASKS = 500;

    public const MAX_DEPTH = 5;

    public const CARD_SWITCHES = ['cover', 'assignee', 'due', 'priority', 'labels', 'subtasks', 'files'];

    private const TYPES = ['task', 'milestone', 'approval'];

    private const PRIORITIES = ['none', 'low', 'medium', 'high', 'urgent'];

    private const FIELD_TYPES = ['text', 'number', 'select', 'multi_select', 'date', 'checkbox'];

    private const VIEWS = ['list', 'board', 'calendar'];

    /** A day offset stays within ten years either way. */
    private const MAX_OFFSET = 3660;

    private int $tasks = 0;

    /** @var array<string, string> field ref → type */
    private array $fieldTypes = [];

    private function __construct(private readonly ?string $workspaceId) {}

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>
     *
     * @throws TemplateRefused
     */
    public static function normalize(string $kind, array $raw, ?string $workspaceId): array
    {
        $self = new self($workspaceId);
        $labels = $self->labels($raw['labels'] ?? []);
        $fields = $self->fields($raw['fields'] ?? []);

        if ($kind === 'task') {
            $node = is_array($raw['task'] ?? null) ? $self->node($raw['task'], 0) : null;
            if ($node === null) {
                throw TemplateRefused::invalid();
            }

            return ['v' => self::VERSION, 'labels' => $labels, 'fields' => $fields, 'task' => $node];
        }

        $sections = [];
        foreach (self::list($raw['sections'] ?? []) as $section) {
            if (! is_array($section) || count($sections) >= 100) {
                continue;
            }
            $name = self::text($section['name'] ?? '', 120);
            if ($name === '') {
                continue;
            }
            $wip = $section['wip_limit'] ?? null;
            $sections[] = [
                'name' => $name,
                'done' => ($section['done'] ?? false) === true,
                'wip_limit' => is_int($wip) && $wip > 0 && $wip <= 999 ? $wip : null,
                'tasks' => $self->nodes($section['tasks'] ?? [], 0),
            ];
        }
        $out = ['v' => self::VERSION, 'labels' => $labels, 'fields' => $fields, 'sections' => $sections, 'loose' => $self->nodes($raw['loose'] ?? [], 0)];
        if (in_array($raw['default_view'] ?? null, self::VIEWS, true)) {
            $out['default_view'] = $raw['default_view'];
        }
        if (is_array($raw['card_defaults'] ?? null)) {
            $card = [];
            foreach (self::CARD_SWITCHES as $switch) {
                if (is_bool($raw['card_defaults'][$switch] ?? null)) {
                    $card[$switch] = $raw['card_defaults'][$switch];
                }
            }
            $refs = array_values(array_filter(self::list($raw['card_defaults']['fields'] ?? []), fn ($r): bool => is_string($r) && isset($self->fieldTypes[$r])));
            if ($refs !== []) {
                $card['fields'] = array_slice(array_values(array_unique($refs)), 0, 4);
            }
            if ($card !== []) {
                $out['card_defaults'] = $card;
            }
        }

        return $out;
    }

    /**
     * Counts and a few names for the gallery card and its preview (Figma 143:22798 dev note 1).
     *
     * @param  array<string, mixed>  $payload  normalized
     * @return array{sections: int, tasks: int, subtasks: int, preview: array{sections: list<string>, tasks: list<string>}}
     */
    public static function summary(string $kind, array $payload): array
    {
        $roots = $kind === 'task' ? [$payload['task']] : [...array_merge(...array_map(fn (array $s): array => $s['tasks'], $payload['sections'] ?: [['tasks' => []]])), ...$payload['loose']];
        $subtasks = 0;
        $count = function (array $nodes) use (&$count, &$subtasks): void {
            foreach ($nodes as $node) {
                $subtasks += count($node['subtasks']);
                $count($node['subtasks']);
            }
        };
        $count($roots);
        $names = fn (array $list, int $n): array => array_map(fn (string $s): string => mb_substr($s, 0, 60), array_slice($list, 0, $n));

        return [
            'sections' => $kind === 'task' ? 0 : count($payload['sections']),
            'tasks' => count($roots),
            'subtasks' => $subtasks,
            'preview' => [
                'sections' => $kind === 'task' ? [] : $names(array_column($payload['sections'], 'name'), 5),
                'tasks' => $names(array_column($kind === 'task' ? $payload['task']['subtasks'] : $roots, 'title'), 5),
            ],
        ];
    }

    /**
     * The nodes in depth-first order (a section's roots, each followed by its subtree) — the order
     * the task writer gives back its ids in.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    public static function flatten(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $out[] = $node;
            array_push($out, ...self::flatten($node['subtasks']));
        }

        return $out;
    }

    /** @return list<array{name: string, color: string}> */
    private function labels(mixed $raw): array
    {
        $out = [];
        foreach (self::list($raw) as $label) {
            $name = is_array($label) ? self::text($label['name'] ?? '', 64) : '';
            if ($name === '' || isset($out[mb_strtolower($name)]) || count($out) >= 200) {
                continue;
            }
            $out[mb_strtolower($name)] = ['name' => $name, 'color' => self::color($label['color'] ?? null)];
        }

        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    private function fields(mixed $raw): array
    {
        $out = [];
        foreach (self::list($raw) as $field) {
            if (! is_array($field) || count($out) >= 20) {
                continue;
            }
            $ref = $field['ref'] ?? null;
            $name = self::text($field['name'] ?? '', 80);
            $type = $field['type'] ?? null;
            if (! is_string($ref) || preg_match('/^[a-z0-9]{1,8}$/', $ref) !== 1 || isset($this->fieldTypes[$ref]) || $name === '' || ! in_array($type, self::FIELD_TYPES, true)) {
                continue;
            }
            $options = [];
            foreach (in_array($type, ['select', 'multi_select'], true) ? self::list($field['options'] ?? []) : [] as $option) {
                $optionName = is_array($option) ? self::text($option['name'] ?? '', 80) : '';
                if ($optionName !== '' && ! isset($options[$optionName]) && count($options) < 50) {
                    $options[$optionName] = ['name' => $optionName, 'color' => self::color($option['color'] ?? null)];
                }
            }
            $this->fieldTypes[$ref] = $type;
            $out[] = ['ref' => $ref, 'name' => $name, 'type' => $type, 'show_on_cards' => ($field['show_on_cards'] ?? false) === true, 'options' => array_values($options)];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function nodes(mixed $raw, int $depth): array
    {
        return array_values(array_filter(array_map(fn ($n): ?array => is_array($n) ? $this->node($n, $depth) : null, self::list($raw))));
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function node(array $raw, int $depth): ?array
    {
        $title = self::text($raw['title'] ?? '', 500);
        if ($title === '') {
            return null;
        }
        if (++$this->tasks > self::MAX_TASKS) {
            throw TemplateRefused::tooLarge();
        }
        $node = [
            'title' => $title,
            'type' => in_array($raw['type'] ?? null, self::TYPES, true) ? $raw['type'] : 'task',
            'priority' => in_array($raw['priority'] ?? null, self::PRIORITIES, true) ? $raw['priority'] : 'none',
            'description' => $this->description($raw['description'] ?? null),
            'start' => self::offset($raw['start'] ?? null),
            'due' => self::offset($raw['due'] ?? null),
            'due_time' => is_string($raw['due_time'] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw['due_time']) === 1 ? $raw['due_time'] : null,
            'estimate' => is_int($raw['estimate'] ?? null) && $raw['estimate'] > 0 ? min(100000, $raw['estimate']) : null,
            'labels' => array_values(array_unique(array_filter(array_map(fn ($l): string => self::text($l, 64), self::list($raw['labels'] ?? []))))),
            'values' => $this->values($raw['values'] ?? []),
            'subtasks' => $depth + 1 < self::MAX_DEPTH ? $this->nodes($raw['subtasks'] ?? [], $depth + 1) : [],
        ];
        if ($node['due'] === null) {
            $node['due_time'] = null;
        }
        $assignee = $raw['assignee'] ?? null;
        if (is_string($assignee) && preg_match('/^[A-Za-z0-9:._@|-]{1,255}$/', $assignee) === 1 && ! str_starts_with($assignee, 'external:')) {
            $node['assignee'] = $assignee;
        }
        if ($node['start'] !== null && $node['due'] !== null && $node['start'] > $node['due']) {
            $node['start'] = null; // a backwards range keeps its due date (T4)
        }

        return $node;
    }

    /** @return array<string, mixed>|null */
    private function description(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        try {
            // Nobody may be mentioned from a template (people are never part of one); task links stay in this workspace.
            $clean = RichText::clean($raw, [], true, $this->workspaceId);

            return $clean->text === '' && $clean->taskRefs === [] ? null : $clean->document;
        } catch (InvalidRichText) {
            return null;
        }
    }

    /** @return list<array<string, mixed>> */
    private function values(mixed $raw): array
    {
        $out = [];
        foreach (self::list($raw) as $value) {
            $ref = is_array($value) ? ($value['field'] ?? null) : null;
            $type = is_string($ref) ? ($this->fieldTypes[$ref] ?? null) : null;
            if ($type === null || isset($out[$ref])) {
                continue;
            }
            $clean = match ($type) {
                'text' => ($t = self::text($value['text'] ?? '', 2000)) === '' ? null : ['text' => $t],
                'number' => is_int($value['number'] ?? null) || is_float($value['number'] ?? null) ? ['number' => $value['number']] : (is_string($value['number'] ?? null) && is_numeric($value['number']) ? ['number' => (float) $value['number']] : null),
                'date' => ($o = self::offset($value['date'] ?? null)) === null ? null : ['date' => $o],
                'checkbox' => ($value['bool'] ?? null) === true ? ['bool' => true] : null,
                'select', 'multi_select' => ($names = array_values(array_unique(array_filter(array_map(fn ($o): string => self::text($o, 80), self::list($value['options'] ?? [])))))) === [] ? null : ['options' => $type === 'select' ? [$names[0]] : $names],
                default => null,
            };
            if ($clean !== null) {
                $out[$ref] = ['field' => $ref, ...$clean];
            }
        }

        return array_values($out);
    }

    private static function offset(mixed $raw): ?int
    {
        return is_int($raw) && abs($raw) <= self::MAX_OFFSET ? $raw : null;
    }

    private static function text(mixed $raw, int $max): string
    {
        return is_string($raw) ? mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $raw)), 0, $max) : '';
    }

    private static function color(mixed $raw): string
    {
        return is_string($raw) && preg_match('/^[a-z0-9-]{1,32}$/', $raw) === 1 ? $raw : 'task';
    }

    /** @return list<mixed> */
    private static function list(mixed $raw): array
    {
        return is_array($raw) && array_is_list($raw) ? $raw : [];
    }
}
