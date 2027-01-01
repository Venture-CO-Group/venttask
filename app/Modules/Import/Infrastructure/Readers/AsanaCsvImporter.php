<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\Contracts\Importer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\Detection;
use App\Modules\Import\Domain\Model\ImportedPerson;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\Model\Source;

/**
 * Asana's project CSV export (spec 11.1 A): flat — a subtask names its parent in "Parent task",
 * every column the export does not know is a custom field whose type is guessed.
 */
final class AsanaCsvImporter implements Importer
{
    private const KNOWN = ['Task ID', 'Created At', 'Completed At', 'Last Modified', 'Name', 'Section/Column', 'Assignee', 'Assignee Email',
        'Start Date', 'Due Date', 'Tags', 'Notes', 'Projects', 'Parent task', 'Blocked By (Dependencies)', 'Blocking (Dependencies)',
        // M6.13 (H55 (5)): the time tracking total becomes a time entry, not a custom field.
        'Actual time'];

    public function format(): string
    {
        return 'asana_csv';
    }

    public function accepts(Source $source): bool
    {
        [$text] = TextFile::decode(substr($source->bytes, 0, 4096));
        $head = strtok($text, "\n") ?: '';

        return str_contains($head, 'Task ID') && str_contains($head, 'Section/Column') && str_contains($head, 'Name');
    }

    public function detect(Source $source): Detection
    {
        [$text, $encoding] = TextFile::decode($source->bytes);
        $delimiter = TextFile::delimiter($text);
        [$columns, $rows] = TextFile::rows($text, $delimiter);

        return new Detection($this->format(), $encoding, $delimiter, count($rows), $columns);
    }

    public function preview(Source $source, int $limit = 20): array
    {
        [$text] = TextFile::decode($source->bytes);
        [$columns, $rows] = TextFile::rows($text, TextFile::delimiter($text));

        return ['columns' => $columns, 'rows' => array_slice($rows, 0, $limit)];
    }

    public function read(Source $source, ?array $columns = null): ImportedProject
    {
        [$text] = TextFile::decode($source->bytes);
        [$header, $rows] = TextFile::rows($text, TextFile::delimiter($text));
        $rows = array_values(array_filter($rows, fn (array $r): bool => ($r['Name'] ?? '') !== '' || ($r['Task ID'] ?? '') !== ''));
        if ($rows === []) {
            throw ImportRefused::empty();
        }

        $fields = [];
        foreach (array_diff($header, self::KNOWN) as $name) {
            $fields[] = FieldInference::field('csv:'.$name, $name, array_column($rows, $name));
        }
        $project = $this->mainProject($rows) ?? pathinfo($source->name, PATHINFO_FILENAME);
        $byName = [];
        foreach ($rows as $row) {
            $byName[$row['Name']] ??= $row['Task ID'];
        }

        $people = [];
        $sections = [];
        $tasks = [];
        $warnings = [];
        foreach ($rows as $row) {
            $assignee = null;
            if (($row['Assignee'] ?? '') !== '' || ($row['Assignee Email'] ?? '') !== '') {
                $email = ($row['Assignee Email'] ?? '') !== '' ? mb_strtolower($row['Assignee Email']) : null;
                $assignee = $email ?? 'name:'.$row['Assignee'];
                $people[$assignee] ??= new ImportedPerson($assignee, $row['Assignee'] !== '' ? $row['Assignee'] : (string) $email, $email);
            }
            $section = ($row['Section/Column'] ?? '') !== '' ? $row['Section/Column'] : null;
            if ($section !== null && ! in_array($section, $sections, true)) {
                $sections[] = $section;
            }
            $parent = null;
            if (($row['Parent task'] ?? '') !== '') {
                $parent = $byName[$row['Parent task']] ?? null;
                if ($parent === null) {
                    $warnings[] = 'import.warning.parent_missing';
                }
            }
            $values = [];
            foreach ($fields as $field) {
                if (($row[$field->name] ?? '') !== '') {
                    $values[$field->key] = $row[$field->name];
                }
            }
            $tasks[] = new ImportedTask(
                externalId: $row['Task ID'] !== '' ? $row['Task ID'] : 'row:'.substr(hash('sha256', mb_strtolower($source->name).'|'.count($tasks)), 0, 24),
                title: $row['Name'],
                notes: $row['Notes'] ?? '',
                section: $section,
                parentExternalId: $parent,
                assigneeKey: $assignee,
                startOn: FieldInference::date($row['Start Date'] ?? ''),
                dueOn: FieldInference::date($row['Due Date'] ?? ''),
                completedAt: FieldInference::instant($row['Completed At'] ?? null),
                createdAt: FieldInference::instant($row['Created At'] ?? null),
                tags: FieldInference::list($row['Tags'] ?? ''),
                fields: $values,
                blockedBy: array_values(array_filter(array_map(fn (string $ref): ?string => ctype_digit($ref) ? $ref : ($byName[$ref] ?? null), FieldInference::list($row['Blocked By (Dependencies)'] ?? '')))),
                otherProjects: array_values(array_diff(FieldInference::list($row['Projects'] ?? ''), [$project])),
                actualMinutes: self::minutes($row['Actual time'] ?? ''),
                actualOn: FieldInference::date($row['Completed At'] ?? '') ?? FieldInference::date($row['Created At'] ?? ''),
            );
        }

        return new ImportedProject($project, null, $sections, $fields, $people, Ordering::parentsFirst($tasks), array_values(array_unique($warnings)));
    }

    /**
     * The "Actual time" cell in minutes: Asana writes a duration field as its minutes ("90"); "1:30"
     * and "1h 30m" are read too. Empty, zero or unreadable: null (nothing is logged).
     */
    public static function minutes(string $value): ?int
    {
        $value = mb_strtolower(trim($value));
        $minutes = null;
        if (preg_match('/^(\d+):([0-5]\d)$/', $value, $m) === 1) {
            $minutes = (int) $m[1] * 60 + (int) $m[2];
        } elseif (preg_match('/^(?:(\d+)\s*h)?\s*(?:(\d+)\s*m(?:in)?)?$/', $value, $m) === 1 && $value !== '') {
            $minutes = (int) ($m[1] ?? 0) * 60 + (int) ($m[2] ?? 0);
        } elseif (($number = FieldInference::number($value)) !== null) {
            $minutes = (int) round($number);
        }

        return $minutes !== null && $minutes > 0 ? min($minutes, 100000) : null;
    }

    /** @param  list<array<string, string>>  $rows */
    private function mainProject(array $rows): ?string
    {
        $count = [];
        foreach ($rows as $row) {
            foreach (FieldInference::list($row['Projects'] ?? '') as $name) {
                $count[$name] = ($count[$name] ?? 0) + 1;
            }
        }
        arsort($count);

        return array_key_first($count);
    }
}
