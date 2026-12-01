<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use Illuminate\Validation\ValidationException;

/**
 * M6.6 E3 (Figma 145:23561, dev note 1): a form's questions. Each one maps to a task field — the
 * title, the description, the due date, a custom field — or to the submitter's name / e-mail, or
 * stays an answer block in the description ("text"). Every form has exactly one title question and
 * one e-mail question (both required); the others at most once (a custom field once each).
 * Labels and help are the editor's words (stored as typed, plain text, never HTML).
 */
final class FormQuestions
{
    public const TARGETS = ['name', 'email', 'title', 'description', 'due', 'field', 'text'];

    /** Custom field types a public form can fill (a person field cannot: the submitter knows no one). */
    public const FIELD_TYPES = ['text', 'number', 'date', 'select', 'multi_select', 'checkbox'];

    public const MAX = 20;

    /**
     * M6.10 (Figma 159:26299): how a "text" question (an answer block in the description) is asked —
     * a short line, a paragraph, or a choice among its own options (one or several). Questions
     * mapped to a task field take their shape from it; theirs is null.
     */
    public const TEXT_KINDS = ['short', 'long', 'single', 'multi'];

    public const MAX_OPTIONS = 50;

    /**
     * @param  mixed  $questions  as the editor sent them
     * @param  array<string, array{type: string, options: list<array{id: string, name: string}>}>  $fields  the project's fields by id
     * @return list<array{key: string, label: string, help: string, required: bool, target: string, field_id: string|null, kind: string|null, options: list<array{id: string, name: string}>}>
     */
    public static function normalize(mixed $questions, array $fields): array
    {
        if (! is_array($questions) || ! array_is_list($questions) || $questions === [] || count($questions) > self::MAX) {
            throw self::invalid('questions', 'form_questions_invalid');
        }
        $out = [];
        $seen = ['keys' => [], 'targets' => [], 'fields' => []];
        foreach ($questions as $i => $q) {
            if (! is_array($q)) {
                throw self::invalid("questions.{$i}", 'form_questions_invalid');
            }
            $key = is_string($q['key'] ?? null) ? $q['key'] : '';
            $label = is_string($q['label'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $q['label']) ?? '') : '';
            $help = is_string($q['help'] ?? null) ? trim($q['help']) : '';
            $target = is_string($q['target'] ?? null) ? $q['target'] : '';
            $fieldId = is_string($q['field_id'] ?? null) ? $q['field_id'] : null;
            if (preg_match('/^[a-z0-9]{1,12}$/', $key) !== 1 || isset($seen['keys'][$key])) {
                throw self::invalid("questions.{$i}.key", 'form_questions_invalid');
            }
            if ($label === '' || mb_strlen($label) > 200 || mb_strlen($help) > 300) {
                throw self::invalid("questions.{$i}.label", 'form_question_label');
            }
            if (! in_array($target, self::TARGETS, true)) {
                throw self::invalid("questions.{$i}.target", 'form_questions_invalid');
            }
            if ($target === 'field') {
                if ($fieldId === null || ! isset($fields[$fieldId]) || ! in_array($fields[$fieldId]['type'], self::FIELD_TYPES, true) || isset($seen['fields'][$fieldId])) {
                    throw self::invalid("questions.{$i}.field_id", 'form_question_field');
                }
                $seen['fields'][$fieldId] = true;
            } else {
                $fieldId = null;
                if ($target !== 'text' && isset($seen['targets'][$target])) {
                    throw self::invalid("questions.{$i}.target", 'form_question_twice');
                }
            }
            [$kind, $options] = $target === 'text' ? self::choices($q, $i) : [null, []];
            $seen['keys'][$key] = true;
            $seen['targets'][$target] = true;
            $out[] = [
                'key' => $key, 'label' => $label, 'help' => $help,
                // The title and the e-mail are always required: a task needs a name, a reply needs an address.
                'required' => in_array($target, ['title', 'email'], true) || (bool) ($q['required'] ?? false),
                'target' => $target, 'field_id' => $fieldId, 'kind' => $kind, 'options' => $options,
            ];
        }
        foreach (['title', 'email'] as $needed) {
            if (! isset($seen['targets'][$needed])) {
                throw self::invalid('questions', "form_needs_{$needed}");
            }
        }

        return $out;
    }

    /**
     * A text question's kind and, for a choice, its own options (plain names, ids the editor made).
     *
     * @param  array<mixed>  $q
     * @return array{0: string, 1: list<array{id: string, name: string}>}
     */
    private static function choices(array $q, int $i): array
    {
        $kind = $q['kind'] ?? 'long';
        if (! is_string($kind) || ! in_array($kind, self::TEXT_KINDS, true)) {
            throw self::invalid("questions.{$i}.kind", 'form_questions_invalid');
        }
        if (! in_array($kind, ['single', 'multi'], true)) {
            return [$kind, []];
        }
        $raw = $q['options'] ?? null;
        if (! is_array($raw) || ! array_is_list($raw) || $raw === [] || count($raw) > self::MAX_OPTIONS) {
            throw self::invalid("questions.{$i}.options", 'form_question_options');
        }
        $options = [];
        foreach ($raw as $o) {
            $id = is_array($o) && is_string($o['id'] ?? null) ? $o['id'] : '';
            $name = is_array($o) && is_string($o['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $o['name']) ?? '') : '';
            if (preg_match('/^[a-z0-9]{1,12}$/', $id) !== 1 || isset($options[$id]) || $name === '' || mb_strlen($name) > 100) {
                throw self::invalid("questions.{$i}.options", 'form_question_options');
            }
            $options[$id] = ['id' => $id, 'name' => $name];
        }

        return [$kind, array_values($options)];
    }

    /**
     * A stored question as the editor and the page read it: forms saved before M6.10 have no kind
     * (a text question was a paragraph) and no options.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public static function read(array $q): array
    {
        $text = ($q['target'] ?? null) === 'text';

        return [...$q, 'kind' => $text ? (is_string($q['kind'] ?? null) ? $q['kind'] : 'long') : null, 'options' => $text && is_array($q['options'] ?? null) ? array_values($q['options']) : []];
    }

    /**
     * The questions a new form starts with, labelled in the editor's language.
     *
     * @param  callable(string): string  $label  message key → text
     * @return list<array{key: string, label: string, help: string, required: bool, target: string, field_id: null, kind: null, options: list<never>}>
     */
    public static function defaults(callable $label): array
    {
        return [
            ['key' => 'name', 'label' => $label('name'), 'help' => '', 'required' => true, 'target' => 'name', 'field_id' => null, 'kind' => null, 'options' => []],
            ['key' => 'email', 'label' => $label('email'), 'help' => '', 'required' => true, 'target' => 'email', 'field_id' => null, 'kind' => null, 'options' => []],
            ['key' => 'title', 'label' => $label('title'), 'help' => '', 'required' => true, 'target' => 'title', 'field_id' => null, 'kind' => null, 'options' => []],
            ['key' => 'details', 'label' => $label('details'), 'help' => '', 'required' => false, 'target' => 'description', 'field_id' => null, 'kind' => null, 'options' => []],
        ];
    }

    private static function invalid(string $path, string $code): ValidationException
    {
        return ValidationException::withMessages([$path => [$code]]);
    }
}
