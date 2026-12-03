<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Automation;

use Illuminate\Validation\ValidationException;

/**
 * ADR-0022: the versioned JSON of an automation rule — one trigger, up to 5 conditions (AND), up to
 * 5 actions in order. normalize() is the schema check on save: anything unknown is a 422 naming the
 * offending path (`trigger.section_id`, `conditions.1.value`, `actions.0.type`, …), so the editor can
 * show it inline. The references it returns (sections, labels, people, custom fields) are checked
 * against the project by the caller. Free text only in add_comment / create_subtask, as plain text
 * (the comment becomes allowlisted Tiptap JSON when it runs).
 */
final class RuleDefinition
{
    public const SCHEMA_VERSION = 1;

    public const MAX_CONDITIONS = 5;

    public const MAX_ACTIONS = 5;

    public const NAME_MAX = 120;

    public const TEXT_MAX = 1000;

    public const TRIGGERS = ['task.created', 'task.moved_to_section', 'task.completed', 'field.changed', 'due.approaching', 'comment.added'];

    /** The fields "Field changed" watches. */
    public const WATCHED_FIELDS = ['priority', 'assignee', 'due_date', 'labels'];

    /** field → the operators it takes. */
    public const CONDITIONS = [
        'priority' => ['is', 'is_not'],
        'assignee' => ['is', 'is_not', 'is_empty', 'is_not_empty'],
        'label' => ['contains', 'not_contains'],
        'section' => ['is', 'is_not'],
        'due_date' => ['is_empty', 'is_not_empty', 'overdue'],
        'title' => ['contains', 'not_contains'],
    ];

    public const ACTIONS = ['assign', 'move_to_section', 'set_field', 'add_label', 'set_due_relative', 'complete', 'add_comment', 'notify', 'create_subtask'];

    public const PRIORITIES = ['none', 'low', 'medium', 'high', 'urgent'];

    public const NOTIFY_TO = ['assignees', 'followers', 'task_creator'];

    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /**
     * @return array{trigger: array<string, mixed>, conditions: list<array<string, mixed>>, actions: list<array<string, mixed>>, refs: array{sections: list<string>, labels: list<string>, people: list<string>, fields: list<string>}}
     */
    public static function normalize(mixed $trigger, mixed $conditions, mixed $actions): array
    {
        $errors = [];
        $refs = ['sections' => [], 'labels' => [], 'people' => [], 'fields' => []];

        $t = is_array($trigger) ? $trigger : [];
        $type = $t['type'] ?? null;
        $outTrigger = ['type' => $type];
        if (! is_string($type) || ! in_array($type, self::TRIGGERS, true)) {
            $errors['trigger.type'] = 'automations.errors.trigger';
        } elseif ($type === 'task.moved_to_section') {
            if (! self::ulid($t['section_id'] ?? null)) {
                $errors['trigger.section_id'] = 'automations.errors.required';
            } else {
                $outTrigger['section_id'] = $t['section_id'];
                $refs['sections'][] = $t['section_id'];
            }
        } elseif ($type === 'field.changed') {
            if (! in_array($t['field'] ?? null, self::WATCHED_FIELDS, true)) {
                $errors['trigger.field'] = 'automations.errors.required';
            } else {
                $outTrigger['field'] = $t['field'];
            }
        } elseif ($type === 'due.approaching') {
            $days = $t['days'] ?? null;
            if (! is_int($days) || $days < 0 || $days > 30) {
                $errors['trigger.days'] = 'automations.errors.days';
            } else {
                $outTrigger['days'] = $days;
            }
        }

        $outConditions = [];
        $list = is_array($conditions) ? array_values($conditions) : [];
        if (! is_array($conditions) && $conditions !== null) {
            $errors['conditions'] = 'automations.errors.conditions';
        }
        if (count($list) > self::MAX_CONDITIONS) {
            $errors['conditions'] = 'automations.errors.too_many';
            $list = [];
        }
        foreach ($list as $i => $c) {
            $c = is_array($c) ? $c : [];
            $field = $c['field'] ?? null;
            $op = $c['op'] ?? null;
            if (! is_string($field) || ! isset(self::CONDITIONS[$field])) {
                $errors["conditions.{$i}.field"] = 'automations.errors.required';

                continue;
            }
            if (! is_string($op) || ! in_array($op, self::CONDITIONS[$field], true)) {
                $errors["conditions.{$i}.op"] = 'automations.errors.required';

                continue;
            }
            $row = ['field' => $field, 'op' => $op];
            if (! in_array($op, ['is_empty', 'is_not_empty', 'overdue'], true)) {
                $value = $c['value'] ?? null;
                $ok = match ($field) {
                    'priority' => in_array($value, self::PRIORITIES, true),
                    'assignee' => self::sub($value),
                    'label', 'section' => self::ulid($value),
                    'title' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 100,
                    default => false,
                };
                if (! $ok) {
                    $errors["conditions.{$i}.value"] = 'automations.errors.value';

                    continue;
                }
                $row['value'] = $field === 'title' ? trim((string) $value) : $value;
                $bucket = ['assignee' => 'people', 'label' => 'labels', 'section' => 'sections'][$field] ?? null;
                if ($bucket !== null) {
                    $refs[$bucket][] = (string) $value;
                }
            }
            $outConditions[] = $row;
        }

        $outActions = [];
        $list = is_array($actions) ? array_values($actions) : [];
        if ($list === []) {
            $errors['actions'] = 'automations.errors.no_actions';
        }
        if (count($list) > self::MAX_ACTIONS) {
            $errors['actions'] = 'automations.errors.too_many';
            $list = [];
        }
        foreach ($list as $i => $a) {
            $a = is_array($a) ? $a : [];
            $kind = $a['type'] ?? null;
            if (! is_string($kind) || ! in_array($kind, self::ACTIONS, true)) {
                $errors["actions.{$i}.type"] = 'automations.errors.required';

                continue;
            }
            $row = ['type' => $kind];
            $bad = null;
            switch ($kind) {
                case 'assign':
                    if (self::sub($a['sub'] ?? null)) {
                        $row['sub'] = (string) $a['sub'];
                        $refs['people'][] = (string) $a['sub'];
                    } else {
                        $bad = 'sub';
                    }
                    break;
                case 'move_to_section':
                    if (self::ulid($a['section_id'] ?? null)) {
                        $row['section_id'] = (string) $a['section_id'];
                        $refs['sections'][] = (string) $a['section_id'];
                    } else {
                        $bad = 'section_id';
                    }
                    break;
                case 'add_label':
                    if (self::ulid($a['label_id'] ?? null)) {
                        $row['label_id'] = (string) $a['label_id'];
                        $refs['labels'][] = (string) $a['label_id'];
                    } else {
                        $bad = 'label_id';
                    }
                    break;
                case 'set_field':
                    $field = $a['field'] ?? null;
                    $value = $a['value'] ?? null;
                    if ($field === 'priority') {
                        if (in_array($value, self::PRIORITIES, true)) {
                            $row += ['field' => 'priority', 'value' => $value];
                        } else {
                            $bad = 'value';
                        }
                    } elseif (self::ulid($field)) {
                        // A custom field: the value is checked against its type when the rule runs.
                        if (($value !== null && ! is_scalar($value)) || (is_string($value) && mb_strlen($value) > 2000)) {
                            $bad = 'value';
                        } else {
                            $row += ['field' => (string) $field, 'value' => $value];
                            $refs['fields'][] = (string) $field;
                        }
                    } else {
                        $bad = 'field';
                    }
                    break;
                case 'set_due_relative':
                    $days = $a['days'] ?? null;
                    if (is_int($days) && $days >= 0 && $days <= 365) {
                        $row['days'] = $days;
                    } else {
                        $bad = 'days';
                    }
                    break;
                case 'add_comment':
                case 'create_subtask':
                    $key = $kind === 'add_comment' ? 'text' : 'title';
                    $max = $kind === 'add_comment' ? self::TEXT_MAX : 200;
                    $text = is_string($a[$key] ?? null) ? trim(str_replace("\0", '', $a[$key])) : '';
                    if ($text !== '' && mb_strlen($text) <= $max) {
                        $row[$key] = $text;
                    } else {
                        $bad = $key;
                    }
                    break;
                case 'notify':
                    $to = $a['to'] ?? null;
                    if (in_array($to, self::NOTIFY_TO, true)) {
                        $row['to'] = $to;
                    } elseif (self::sub($to)) {
                        $row['to'] = $to;
                        $refs['people'][] = (string) $to;
                    } else {
                        $bad = 'to';
                    }
                    break;
            }
            if ($bad !== null) {
                $errors["actions.{$i}.{$bad}"] = 'automations.errors.value';

                continue;
            }
            $outActions[] = $row;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'trigger' => $outTrigger,
            'conditions' => $outConditions,
            'actions' => $outActions,
            'refs' => array_map(fn (array $ids): array => array_values(array_unique($ids)), $refs),
        ];
    }

    public static function name(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw ValidationException::withMessages(['name' => 'automations.errors.name']);
        }

        return $name;
    }

    private static function ulid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::ULID, $value) === 1;
    }

    private static function sub(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9:._@|-]{1,255}$/', $value) === 1;
    }
}
