<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\Contracts\ChoosesColumns;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\Detection;
use App\Modules\Import\Domain\Model\ImportedPerson;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\Model\Source;

/**
 * Any CSV (spec 11.5): the person tells which column is what; unmapped columns become custom
 * fields (typed by guess) unless skipped. Rows have no ids, so the external id is the row's
 * content hash — a re-import of the same file finds the same tasks.
 */
final class GenericCsvImporter implements ChoosesColumns
{
    public const ROLES = ['title', 'notes', 'section', 'assignee', 'assignee_email', 'start_on', 'due_on', 'completed_at', 'tags', 'parent'];

    /** Header words that suggest a role, for the wizard's first guess (any of the five languages). */
    private const GUESSES = [
        'title' => ['name', 'title', 'task', 'név', 'cím', 'feladat', 'titel', 'aufgabe', 'название', 'задача', 'nombre', 'título', 'tarea'],
        'notes' => ['notes', 'description', 'leírás', 'megjegyzés', 'beschreibung', 'описание', 'descripción'],
        'section' => ['section', 'column', 'status', 'szekció', 'oszlop', 'állapot', 'spalte', 'раздел', 'статус', 'sección', 'estado'],
        'assignee' => ['assignee', 'owner', 'felelős', 'zuständig', 'исполнитель', 'responsable'],
        'assignee_email' => ['email', 'e-mail'],
        'start_on' => ['start', 'kezdés', 'kezdő', 'beginn', 'начало', 'inicio'],
        'due_on' => ['due', 'deadline', 'határidő', 'fällig', 'срок', 'vencimiento'],
        'completed_at' => ['completed', 'done', 'kész', 'erledigt', 'выполнено', 'completado'],
        'tags' => ['tags', 'labels', 'címkék', 'címke', 'etiketten', 'метки', 'etiquetas'],
        'parent' => ['parent', 'szülő', 'übergeordnet', 'родитель', 'padre'],
    ];

    public static function roles(): array
    {
        return self::ROLES;
    }

    public function guessColumns(Source $source): array
    {
        return self::guess($this->detect($source)->columns);
    }

    public function format(): string
    {
        return 'generic_csv';
    }

    public function accepts(Source $source): bool
    {
        // A JSON that is not Asana's, a spreadsheet, a PDF…: not a CSV, whatever it is named.
        return ! in_array($source->extension(), ['json', 'xlsx', 'xls', 'pdf', 'zip'], true) && ! str_contains(substr($source->bytes, 0, 4096), "\0");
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

    /**
     * The wizard's first guess: role → column.
     *
     * @param  list<string>  $columns
     * @return array<string, string>
     */
    public static function guess(array $columns): array
    {
        $map = [];
        foreach (self::GUESSES as $role => $words) {
            foreach ($columns as $column) {
                $name = mb_strtolower($column);
                if (! in_array($column, $map, true) && array_filter($words, fn (string $w): bool => str_contains($name, $w)) !== []) {
                    $map[$role] = $column;

                    break;
                }
            }
        }

        return $map;
    }

    public function read(Source $source, ?array $columns = null): ImportedProject
    {
        $columns ??= [];
        $title = $columns['title'] ?? null;
        [$text] = TextFile::decode($source->bytes);
        [$header, $rows] = TextFile::rows($text, TextFile::delimiter($text));
        if ($title === null || ! in_array($title, $header, true)) {
            throw ImportRefused::noTitleColumn();
        }
        $rows = array_values(array_filter($rows, fn (array $r): bool => $r[$title] !== ''));
        if ($rows === []) {
            throw ImportRefused::empty();
        }
        $col = fn (array $row, string $role): string => isset($columns[$role]) ? (string) ($row[$columns[$role]] ?? '') : '';
        $skipped = array_values(array_filter(explode(',', $columns['skip'] ?? '')));
        $fields = [];
        foreach (array_diff($header, array_intersect_key($columns, array_flip(self::ROLES)), $skipped) as $name) {
            $fields[] = FieldInference::field('csv:'.$name, $name, array_column($rows, $name));
        }

        $ids = [];
        $byTitle = [];
        // The file's name is part of a row's id: two files may each have a "Todo" — they are different tasks.
        $file = mb_strtolower($source->name);
        foreach ($rows as $i => $row) {
            $id = 'row:'.substr(hash('sha256', $file.'|'.$row[$title].'|'.$col($row, 'section').'|'.$col($row, 'parent')), 0, 24);
            $n = 1;
            while (in_array($id, $ids, true)) {
                $id = 'row:'.substr(hash('sha256', $file.'|'.$row[$title].'|'.$col($row, 'section').'|'.$col($row, 'parent').'|'.(++$n)), 0, 24);
            }
            $ids[$i] = $id;
            $byTitle[$row[$title]] ??= $id;
        }

        $people = [];
        $sections = [];
        $tasks = [];
        foreach ($rows as $i => $row) {
            $name = $col($row, 'assignee');
            $email = $col($row, 'assignee_email');
            $assignee = null;
            if ($name !== '' || $email !== '') {
                $assignee = $email !== '' ? mb_strtolower($email) : 'name:'.$name;
                $people[$assignee] ??= new ImportedPerson($assignee, $name !== '' ? $name : $email, $email !== '' ? mb_strtolower($email) : null);
            }
            $section = $col($row, 'section') !== '' ? $col($row, 'section') : null;
            if ($section !== null && ! in_array($section, $sections, true)) {
                $sections[] = $section;
            }
            $completed = $col($row, 'completed_at');
            $values = [];
            foreach ($fields as $field) {
                if (($row[$field->name] ?? '') !== '') {
                    $values[$field->key] = $row[$field->name];
                }
            }
            $tasks[] = new ImportedTask(
                externalId: $ids[$i],
                title: $row[$title],
                notes: $col($row, 'notes'),
                section: $section,
                parentExternalId: $col($row, 'parent') !== '' ? ($byTitle[$col($row, 'parent')] ?? null) : null,
                assigneeKey: $assignee,
                startOn: FieldInference::date($col($row, 'start_on')),
                dueOn: FieldInference::date($col($row, 'due_on')),
                completedAt: FieldInference::instant($completed) ?? (in_array(mb_strtolower($completed), ['1', 'x', 'yes', 'true', 'igen', 'kész', 'ja', 'да', 'sí', 'si', 'done'], true) ? gmdate('Y-m-d\T00:00:00\Z') : null),
                tags: FieldInference::list($col($row, 'tags')),
                fields: $values,
            );
        }

        return new ImportedProject(pathinfo($source->name, PATHINFO_FILENAME), null, $sections, $fields, $people, Ordering::parentsFirst($tasks));
    }
}
