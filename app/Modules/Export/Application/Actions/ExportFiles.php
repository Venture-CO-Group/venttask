<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Actions;

use App\Modules\Platform\Domain\SpreadsheetCell;

/**
 * The two project formats (spec 11.6). The CSV has Asana's export columns, the JSON Asana's export
 * shape (`data`, `gid`, `memberships`, `custom_fields`…) — a file from here imports again (here or
 * into Asana-like tools) with the same counts. A cell a spreadsheet would run as a formula is text.
 */
final class ExportFiles
{
    private const CSV_COLUMNS = ['Task ID', 'Created At', 'Completed At', 'Last Modified', 'Name', 'Section/Column', 'Assignee', 'Assignee Email',
        'Start Date', 'Due Date', 'Tags', 'Notes', 'Projects', 'Parent task', 'Blocked By (Dependencies)', 'Blocking (Dependencies)',
        // M7.2a (ADR-0027): every assignee, in order — after the columns that were there before, so their places stay.
        'Assignees'];

    /** @param  array{project: array{id: string, name: string}, tasks: list<array<string, mixed>>, fields: list<array<string, mixed>>}  $export */
    public static function csv(array $export, bool $comments = false): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }
        $fieldNames = array_map(fn (array $f): string => (string) $f['name'], $export['fields']);
        // Field names are typed by project editors: the header is neutralised like every cell.
        // M6.10 (Figma 156:26226): "Comments" ticked adds one column at the end (the file only grows).
        fputcsv($stream, array_map(self::cell(...), [...self::CSV_COLUMNS, ...$fieldNames, ...($comments ? ['Comments'] : [])]), ',', '"', '');
        foreach ($export['tasks'] as $t) {
            $row = [
                $t['id'], substr((string) $t['created_at'], 0, 10), $t['completed_at'] === null ? '' : substr((string) $t['completed_at'], 0, 10), substr((string) $t['updated_at'], 0, 10),
                $t['title'], $t['parent_id'] === null ? (string) ($t['section'] ?? '') : '', $t['assignee']['name'] ?? '', $t['assignee']['email'] ?? '',
                (string) ($t['start_on'] ?? ''), $t['due_at'] !== null ? substr((string) $t['due_at'], 0, 10) : (string) ($t['due_on'] ?? ''),
                implode(',', $t['labels']), $t['notes'], $t['parent_id'] === null ? $export['project']['name'] : '', (string) ($t['parent_title'] ?? ''),
                implode(',', $t['blocked_by']), '',
                implode(', ', array_map(fn (array $a): string => (string) $a['name'], $t['assignees'] ?? [])),
            ];
            foreach ($export['fields'] as $field) {
                $row[] = (string) ($t['values'][$field['id']] ?? '');
            }
            if ($comments) {
                $row[] = implode("\n", array_map(fn (array $c): string => $c['author'].': '.$c['text'], $t['comments']));
            }
            fputcsv($stream, array_map(self::cell(...), $row), ',', '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return "\xEF\xBB\xBF".$csv; // the BOM tells Excel it is UTF-8 (Asana's own export has it too)
    }

    /**
     * @param  array{project: array{id: string, name: string}, tasks: list<array<string, mixed>>, fields: list<array<string, mixed>>}  $export
     * @return array<string, mixed>
     */
    public static function asanaShape(array $export): array
    {
        $project = ['gid' => $export['project']['id'], 'name' => $export['project']['name'], 'resource_type' => 'project'];
        $types = ['text' => 'text', 'number' => 'number', 'select' => 'enum', 'multi_select' => 'multi_enum', 'date' => 'date', 'person' => 'text', 'checkbox' => 'text'];

        return ['data' => array_map(fn (array $t): array => [
            'gid' => $t['id'],
            'resource_type' => 'task',
            'name' => $t['title'],
            'notes' => $t['notes'],
            'completed' => $t['completed_at'] !== null,
            'completed_at' => $t['completed_at'],
            'created_at' => $t['created_at'],
            'modified_at' => $t['updated_at'],
            'start_on' => $t['start_on'],
            'due_on' => $t['due_at'] === null ? $t['due_on'] : null,
            'due_at' => $t['due_at'],
            'assignee' => $t['assignee'] === null ? null : array_filter(['gid' => $t['assignee']['sub'], 'name' => $t['assignee']['name'], 'email' => $t['assignee']['email']]),
            // Not an Asana field (Asana has one assignee): the whole ordered list, M7.2a.
            'assignees' => array_map(fn (array $a): array => array_filter(['gid' => $a['sub'], 'name' => $a['name'], 'email' => $a['email']]), $t['assignees'] ?? []),
            'parent' => $t['parent_id'] === null ? null : ['gid' => $t['parent_id']],
            'projects' => $t['parent_id'] === null ? [$project] : [],
            'memberships' => $t['parent_id'] === null ? [['project' => $project, 'section' => $t['section'] === null ? null : ['name' => $t['section']]]] : [],
            'tags' => array_map(fn (string $name): array => ['gid' => 'label:'.mb_strtolower($name), 'name' => $name], $t['labels']),
            'dependencies' => array_map(fn (string $id): array => ['gid' => $id], $t['blocked_by']),
            'custom_fields' => array_values(array_filter(array_map(function (array $f) use ($t, $types): ?array {
                $value = $t['values'][$f['id']] ?? null;
                if ($value === null) {
                    return null;
                }
                $type = $types[$f['type']] ?? 'text';

                return ['gid' => $f['id'], 'name' => $f['name'], 'resource_subtype' => $type, 'display_value' => $value]
                    + match ($type) {
                        'enum' => ['enum_value' => ['name' => $value]],
                        'multi_enum' => ['multi_enum_values' => array_map(fn (string $v): array => ['name' => $v], explode(', ', $value))],
                        'number' => ['number_value' => is_numeric($value) ? $value + 0 : null],
                        'date' => ['date_value' => ['date' => $value]],
                        default => ['text_value' => $value],
                    };
            }, $export['fields']))),
            '__comments' => array_map(fn (array $c): array => ['gid' => 'comment:'.$c['id'], 'text' => $c['text'], 'created_at' => $c['created_at'], 'created_by' => ['name' => $c['author']]], $t['comments']),
        ], $export['tasks'])];
    }

    /** @param  array{project: array{id: string, name: string}, tasks: list<array<string, mixed>>, fields: list<array<string, mixed>>}  $export */
    public static function json(array $export): string
    {
        return (string) json_encode([...self::asanaShape($export), 'venttask_export' => ['version' => 1, 'project' => $export['project'], 'exported_at' => gmdate('Y-m-d\TH:i:s\Z')]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function filename(string $name, string $extension): string
    {
        $base = trim((string) preg_replace('/[^\pL\pN._-]+/u', '-', $name), '-');

        return ($base !== '' ? mb_substr($base, 0, 80) : 'project').'.'.$extension;
    }

    /** M5.6 S7: one rule for every CSV of the app (SpreadsheetCell). */
    private static function cell(mixed $value): string
    {
        return SpreadsheetCell::safe($value);
    }
}
