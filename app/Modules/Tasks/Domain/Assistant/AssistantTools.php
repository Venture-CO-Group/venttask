<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Assistant;

/**
 * M6.9 (ADR-0016): the assistant's tool allowlist and the strict shape of every argument. The model
 * only ever proposes calls to these nine tools; the server checks each call against its schema here
 * (unknown tool, unknown field, wrong type, bad id → the line is rejected and marked, never guessed),
 * then against what the person may see and do (PlanWithAssistant). Nothing is written by a tool call:
 * a call becomes a line of a plan the person reviews and applies.
 *
 * A call may name things the same plan creates with `*_ref` (its own `ref`, e.g. "p1"), and things
 * that already exist with `*_id`. A person or project the model could not find in the workspace data
 * goes into `unknown_assignee` / `unknown_project` with the words the person used — never invented.
 */
final class AssistantTools
{
    public const NAMES = ['create_project', 'create_section', 'create_task', 'update_task', 'move_task', 'assign', 'set_dates', 'add_subtasks', 'apply_template'];

    public const PRIORITIES = ['none', 'low', 'medium', 'high', 'urgent'];

    public const TYPES = ['task', 'milestone'];

    public const MAX_SUBTASKS = 20;

    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    private const REF = '/^[a-z][a-z0-9_-]{0,31}$/';

    private const DATE = '/^\d{4}-\d{2}-\d{2}$/';

    private const SUB = '/^[A-Za-z0-9:._@|-]{1,255}$/';

    private const TEMPLATE = '/^([0-9A-HJKMNP-TV-Z]{26}|starter:[a-z_]{1,32})$/';

    /**
     * Field → [type, required]. Types: ref, ulid, date, sub, text:N, enum:priority, enum:type, bool,
     * template, titles.
     *
     * @var array<string, array<string, array{0: string, 1: bool}>>
     */
    private const FIELDS = [
        'create_project' => [
            'ref' => ['ref', true], 'name' => ['text:120', true], 'template_id' => ['template', false], 'start_on' => ['date', false],
        ],
        'create_section' => [
            'ref' => ['ref', true], 'name' => ['text:120', true], 'project_id' => ['ulid', false], 'project_ref' => ['ref', false], 'unknown_project' => ['text:120', false],
        ],
        'create_task' => [
            'ref' => ['ref', true], 'title' => ['text:500', true], 'project_id' => ['ulid', false], 'project_ref' => ['ref', false], 'unknown_project' => ['text:120', false],
            'section_id' => ['ulid', false], 'section_ref' => ['ref', false], 'parent_id' => ['ulid', false], 'parent_ref' => ['ref', false],
            'assignee_sub' => ['sub', false], 'unknown_assignee' => ['text:120', false], 'start_on' => ['date', false], 'due_on' => ['date', false],
            'priority' => ['enum:priority', false], 'type' => ['enum:type', false],
        ],
        'update_task' => [
            'task_id' => ['ulid', true], 'title' => ['text:500', false], 'priority' => ['enum:priority', false], 'completed' => ['bool', false],
        ],
        'move_task' => [
            'task_id' => ['ulid', true], 'project_id' => ['ulid', false], 'section_id' => ['ulid', false], 'section_ref' => ['ref', false],
        ],
        'assign' => [
            'task_id' => ['ulid', true], 'assignee_sub' => ['sub', false], 'unknown_assignee' => ['text:120', false], 'unassign' => ['bool', false],
        ],
        'set_dates' => [
            'task_id' => ['ulid', true], 'start_on' => ['date', false], 'due_on' => ['date', false], 'clear_start' => ['bool', false], 'clear_due' => ['bool', false],
        ],
        'add_subtasks' => [
            'parent_id' => ['ulid', false], 'parent_ref' => ['ref', false], 'titles' => ['titles', true],
        ],
        'apply_template' => [
            'template_id' => ['template', true], 'project_id' => ['ulid', false], 'project_ref' => ['ref', false], 'unknown_project' => ['text:120', false],
            'section_id' => ['ulid', false], 'section_ref' => ['ref', false],
        ],
    ];

    /**
     * The call's arguments when they have exactly this tool's shape — trimmed texts, nothing else.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidToolCall
     */
    public static function check(string $tool, mixed $input): array
    {
        $fields = self::FIELDS[$tool] ?? throw new InvalidToolCall('unknown_tool');
        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            throw new InvalidToolCall('invalid_arguments');
        }
        $out = [];
        foreach ($input as $key => $value) {
            if (! is_string($key) || ! isset($fields[$key])) {
                throw new InvalidToolCall('invalid_arguments'); // an extra field: refused, never ignored
            }
            if ($value === null) {
                continue; // an optional field sent as null is the same as left out
            }
            $out[$key] = self::value($fields[$key][0], $value);
        }
        foreach ($fields as $key => [, $required]) {
            if ($required && ! array_key_exists($key, $out)) {
                throw new InvalidToolCall('invalid_arguments');
            }
        }
        self::rules($tool, $out);

        return $out;
    }

    private static function value(string $type, mixed $value): mixed
    {
        $fail = fn (): never => throw new InvalidToolCall('invalid_arguments');
        if (str_starts_with($type, 'text:')) {
            if (! is_string($value)) {
                $fail();
            }
            $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');
            if ($text === '' || mb_strlen($text) > (int) substr($type, 5)) {
                $fail();
            }

            return $text;
        }

        return match ($type) {
            'ref' => is_string($value) && preg_match(self::REF, $value) === 1 ? $value : $fail(),
            'ulid' => is_string($value) && preg_match(self::ULID, $value) === 1 ? $value : $fail(),
            'sub' => is_string($value) && preg_match(self::SUB, $value) === 1 ? $value : $fail(),
            'template' => is_string($value) && preg_match(self::TEMPLATE, $value) === 1 ? $value : $fail(),
            'date' => is_string($value) && preg_match(self::DATE, $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : $fail(),
            'bool' => is_bool($value) ? $value : $fail(),
            'enum:priority' => is_string($value) && in_array($value, self::PRIORITIES, true) ? $value : $fail(),
            'enum:type' => is_string($value) && in_array($value, self::TYPES, true) ? $value : $fail(),
            'titles' => self::titles($value),
            default => $fail(),
        };
    }

    /** @return list<string> */
    private static function titles(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::MAX_SUBTASKS) {
            throw new InvalidToolCall('invalid_arguments');
        }

        return array_map(fn (mixed $title): string => self::value('text:500', $title), $value);
    }

    /**
     * What the shape alone cannot say: one of two ways to name a thing, never both; a change that
     * changes something.
     *
     * @param  array<string, mixed>  $a
     */
    private static function rules(string $tool, array $a): void
    {
        $count = fn (string ...$keys): int => count(array_filter($keys, fn (string $k): bool => array_key_exists($k, $a)));
        $ok = match ($tool) {
            'create_section' => $count('project_id', 'project_ref', 'unknown_project') === 1,
            'create_task' => $count('project_id', 'project_ref', 'unknown_project') <= 1 && $count('section_id', 'section_ref') <= 1
                && $count('parent_id', 'parent_ref') <= 1 && $count('assignee_sub', 'unknown_assignee') <= 1
                && ! ($count('parent_id', 'parent_ref') === 1 && $count('project_id', 'project_ref', 'unknown_project', 'section_id', 'section_ref') > 0)
                && ($count('section_id', 'section_ref') === 0 || $count('project_id', 'project_ref') === 1),
            'update_task' => $count('title', 'priority', 'completed') >= 1,
            'move_task' => $count('section_id', 'section_ref') === 1,
            'assign' => $count('assignee_sub', 'unknown_assignee', 'unassign') === 1 && ($a['unassign'] ?? true) === true,
            'set_dates' => $count('start_on', 'due_on', 'clear_start', 'clear_due') >= 1 && $count('start_on', 'clear_start') <= 1 && $count('due_on', 'clear_due') <= 1
                && ($a['clear_start'] ?? true) === true && ($a['clear_due'] ?? true) === true,
            'add_subtasks' => $count('parent_id', 'parent_ref') === 1,
            'apply_template' => $count('project_id', 'project_ref', 'unknown_project') === 1 && $count('section_id', 'section_ref') <= 1,
            default => true,
        };
        if (! $ok) {
            throw new InvalidToolCall('invalid_arguments');
        }
    }

    /**
     * The tools as the Messages API takes them (JSON schemas, closed objects; every property is a string,
     * boolean or list of strings — the server checks the rest).
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        $describe = [
            'create_project' => 'Propose a new project. Optionally from a template (template_id from workspace_data.templates, kind "project") with its dates counted from start_on.',
            'create_section' => 'Propose a new section (board column) in a project: an existing one (project_id) or one this plan creates (project_ref).',
            'create_task' => 'Propose a new task. Put it in a project (project_id or project_ref) and optionally a section, or under a parent task (parent_id or parent_ref). Dates are YYYY-MM-DD in the user\'s time zone.',
            'update_task' => 'Propose changing an existing task\'s title, priority or completion. task_id must come from workspace_data.tasks.',
            'move_task' => 'Propose moving an existing task to another section of a project it is in.',
            'assign' => 'Propose assigning an existing task to a member (assignee_sub from workspace_data.members), or unassigning it.',
            'set_dates' => 'Propose setting or clearing an existing task\'s start and due dates (YYYY-MM-DD).',
            'add_subtasks' => 'Propose subtasks under an existing task (parent_id) or one this plan creates (parent_ref).',
            'apply_template' => 'Propose adding a task template (template_id of kind "task") into a project.',
        ];
        $props = [
            'ref' => ['type' => 'string', 'description' => 'Your short handle for this new item (lowercase, e.g. "p1"), so later calls can refer to it.'],
            'name' => ['type' => 'string'], 'title' => ['type' => 'string'],
            'template_id' => ['type' => 'string'], 'start_on' => ['type' => 'string', 'description' => 'YYYY-MM-DD'], 'due_on' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'project_id' => ['type' => 'string'], 'project_ref' => ['type' => 'string'], 'section_id' => ['type' => 'string'], 'section_ref' => ['type' => 'string'],
            'parent_id' => ['type' => 'string'], 'parent_ref' => ['type' => 'string'], 'task_id' => ['type' => 'string'],
            'assignee_sub' => ['type' => 'string', 'description' => 'A sub from workspace_data.members.'],
            'unknown_assignee' => ['type' => 'string', 'description' => 'The person exactly as the user named them, when no member matches. Never guess a member.'],
            'unknown_project' => ['type' => 'string', 'description' => 'The project exactly as the user named it, when no project matches. Never guess one.'],
            'priority' => ['type' => 'string', 'enum' => self::PRIORITIES], 'type' => ['type' => 'string', 'enum' => self::TYPES],
            'completed' => ['type' => 'boolean'], 'unassign' => ['type' => 'boolean'], 'clear_start' => ['type' => 'boolean'], 'clear_due' => ['type' => 'boolean'],
            'titles' => ['type' => 'array', 'items' => ['type' => 'string']],
        ];
        $out = [];
        foreach (self::FIELDS as $tool => $fields) {
            $properties = [];
            $required = [];
            foreach ($fields as $key => [, $isRequired]) {
                $properties[$key] = $props[$key];
                if ($isRequired) {
                    $required[] = $key;
                }
            }
            $out[] = [
                'name' => $tool,
                'description' => $describe[$tool],
                'input_schema' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
                // No `strict`: the API caps strict tools at 24 optional parameters in all (these have 38,
                // incident 2026-12-02: every plan failed with 400). The server still checks every argument
                // (check()), so a call outside the shape is refused all the same.
            ];
        }

        return $out;
    }
}
