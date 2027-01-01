<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\Contracts\ChoosesColumns;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\Detection;
use App\Modules\Import\Domain\Model\ImportedField;
use App\Modules\Import\Domain\Model\ImportedPerson;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\Model\Source;

/**
 * monday.com's "Export to Excel" of one board (M8.1, ADR-0028): groups → sections, items → tasks,
 * subitems → subtasks. The file has no types, e-mails, comments or files; types are guessed and
 * people are matched by hand in the wizard.
 */
final class MondayXlsxImporter implements ChoosesColumns
{
    /** The file read last: recognising one reads it for its facts, its preview, its columns and its counts. */
    private ?Source $source = null;

    private ?MondaySheet $sheet = null;

    private const ROLES = ['assignee', 'status', 'done', 'start_on', 'due_on', 'notes', 'tags'];

    public function format(): string
    {
        return 'monday_xlsx';
    }

    public static function roles(): array
    {
        return self::ROLES;
    }

    public function accepts(Source $source): bool
    {
        if (! XlsxSheet::looksLike($source->bytes)) {
            return false;
        }

        try {
            return MondaySheet::from(XlsxSheet::rows($source->bytes, 20)) !== null;
        } catch (ImportRefused $e) {
            if ($e->errorCode() === 'import_sheet_too_large') {
                throw $e; // say so, instead of "cannot be read"
            }

            return false;
        }
    }

    public function detect(Source $source): Detection
    {
        $sheet = $this->sheet($source);
        $labels = [];
        foreach ($sheet->header as $column) {
            $field = FieldInference::field($column, $column, $this->column($sheet, $column));
            if ($field->type === 'select' || MondayWords::status($column)) {
                $labels[$column] = array_slice(array_values(array_unique(array_filter($this->column($sheet, $column), fn (string $v): bool => $v !== '' && mb_strlen($v) <= 255))), 0, 100);
            }
        }

        return new Detection($this->format(), 'utf-8', null, count($sheet->items), $sheet->header, $labels);
    }

    public function preview(Source $source, int $limit = 20): array
    {
        $sheet = $this->sheet($source);

        // The group first: in the file it is a line of its own. "#section" is a key the wizard names.
        return ['columns' => ['#section', ...$sheet->header], 'rows' => array_map(
            fn (array $item): array => ['#section' => $item['group'], ...$item['cells']],
            array_slice($sheet->items, 0, $limit),
        )];
    }

    public function guessColumns(Source $source): array
    {
        return $this->guess($this->sheet($source));
    }

    public function read(Source $source, ?array $columns = null): ImportedProject
    {
        $sheet = $this->sheet($source);
        if ($sheet->items === []) {
            throw ImportRefused::empty();
        }
        $board = $sheet->board !== '' ? $sheet->board : pathinfo($source->name, PATHINFO_FILENAME);
        $skipped = array_values(array_filter(explode(',', $columns['skip'] ?? '')));
        $roles = $columns === null ? $this->guess($sheet) : array_diff_key($columns, ['skip' => true]);
        $subRoles = $sheet->subHeader === [] ? [] : [...$this->rolesOf($sheet->subHeader, $this->subRows($sheet)), ...array_intersect_key($roles, ['done' => true])];
        $fields = array_diff_key($this->fields($sheet, $roles, $subRoles), array_flip($skipped));

        $people = [];
        $tasks = [];
        $used = [];
        $idColumn = $this->idColumn($sheet->header);
        $subIdColumn = $this->idColumn($sheet->subHeader);
        $name = $sheet->header[0];
        foreach ($sheet->items as $item) {
            $id = $this->id($board, null, $item['cells'][$name], $idColumn === null ? '' : $item['cells'][$idColumn], $used);
            $tasks[] = $this->task($id, null, $item['group'], $item['cells'][$name], $item['cells'], $roles, $fields, $people);
            foreach ($item['subitems'] as $cells) {
                $title = $cells[$sheet->subHeader[1]];
                $subId = $this->id($board, $id, $title, $subIdColumn === null ? '' : $cells[$subIdColumn], $used);
                $tasks[] = $this->task($subId, $id, null, $title, $cells, $subRoles, $fields, $people);
            }
        }

        return new ImportedProject($board, null, $sheet->groups, array_values($fields), $people, $tasks,
            description: $sheet->description, notices: $sheet->unread > 0 ? ['rows_unread' => $sheet->unread] : []);
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $roles
     * @param  array<string, ImportedField>  $fields  by column name
     * @param  array<string, ImportedPerson>  $people  filled
     */
    private function task(string $id, ?string $parent, ?string $group, string $title, array $cells, array $roles, array $fields, array &$people): ImportedTask
    {
        $cell = fn (string $role): string => isset($roles[$role]) ? ($cells[$roles[$role]] ?? '') : '';
        $assignees = $this->people($cell('assignee'), $people);
        $status = $cell('status');
        // The label chosen is one of the board's; a subitem has its own status column, with its own labels.
        $done = $status !== '' && ($status === ($roles['done'] ?? null) || ((! isset($roles['done']) || $parent !== null) && MondayWords::done($status)));
        $values = [];
        foreach ($cells as $column => $value) {
            $field = $fields[$column] ?? null;
            if ($field !== null && $value !== '') {
                $values[$field->key] = match ($field->type) {
                    'person' => $this->people($value, $people),
                    'date' => (string) FieldInference::date($value),
                    default => $value,
                };
            }
        }

        return new ImportedTask(
            externalId: $id,
            title: $title,
            notes: $cell('notes'),
            section: $group,
            parentExternalId: $parent,
            assigneeKey: $assignees[0] ?? null,
            startOn: FieldInference::date($cell('start_on')),
            dueOn: FieldInference::date($cell('due_on')),
            // The file does not say when it was done: the import's own time (a re-import keeps the first).
            completedAt: $done ? gmdate('Y-m-d\TH:i:s\Z') : null,
            tags: FieldInference::list($cell('tags')),
            fields: $values,
            coAssigneeKeys: array_slice($assignees, 1),
        );
    }

    /**
     * The columns without a role become fields — the status too, with its labels (the done state is
     * only derived from it).
     *
     * @param  array<string, string>  $roles
     * @param  array<string, string>  $subRoles
     * @return array<string, ImportedField> by column name
     */
    private function fields(MondaySheet $sheet, array $roles, array $subRoles): array
    {
        $taken = fn (array $r): array => array_values(array_diff_key($r, ['status' => true, 'done' => true]));
        $wanted = array_diff(array_slice($sheet->header, 1), $taken($roles), array_filter($sheet->header, $this->structural(...)));
        $subWanted = array_diff(array_slice($sheet->subHeader, 2), $taken($subRoles), array_filter($sheet->subHeader, $this->structural(...)));
        $fields = [];
        foreach (array_unique([...$wanted, ...$subWanted]) as $column) {
            $values = [
                ...(in_array($column, $wanted, true) ? $this->column($sheet, $column) : []),
                ...(in_array($column, $subWanted, true) ? array_column($this->subRows($sheet), $column) : []),
            ];
            $filled = array_values(array_unique(array_filter($values, fn (string $v): bool => $v !== '')));
            if ($filled === []) {
                continue; // an empty column would only use up one of the project's fields
            }
            $key = 'monday:'.mb_strtolower($column);
            $fields[$column] = match (true) {
                MondayWords::people($column) => new ImportedField($key, $column, 'person', inferred: true),
                $column === ($roles['status'] ?? null), MondayWords::status($column) => new ImportedField($key, $column, 'select', $filled, inferred: true),
                default => FieldInference::field($key, $column, $values),
            };
        }

        return $fields;
    }

    /** @return array<string, string> */
    private function guess(MondaySheet $sheet): array
    {
        return $this->rolesOf($sheet->header, array_column($sheet->items, 'cells'));
    }

    /**
     * @param  list<string>  $header
     * @param  list<array<string, string>>  $rows
     * @return array<string, string>
     */
    private function rolesOf(array $header, array $rows): array
    {
        $roles = [];
        $dates = [];
        foreach (array_slice($header, 1) as $column) {
            $filled = array_values(array_filter(array_column($rows, $column), fn (string $v): bool => $v !== ''));
            if ($filled === [] || $this->structural($column)) {
                continue;
            }
            if (array_filter($filled, fn (string $v): bool => FieldInference::date($v) === null) === []) {
                $dates[] = $column;
            } elseif (MondayWords::people($column)) {
                $roles['assignee'] ??= $column;
            } elseif (MondayWords::tags($column)) {
                $roles['tags'] ??= $column;
            } elseif (MondayWords::notes($column)) {
                $roles['notes'] ??= $column;
            } elseif (! isset($roles['status']) && (MondayWords::status($column) || array_filter($filled, MondayWords::done(...)) !== [])) {
                $roles['status'] = $column;
            }
        }
        // A Timeline is two columns next to each other, "X - Start" and "X - End"; else the first date is the due date.
        foreach ($dates as $i => $column) {
            $end = $dates[$i + 1] ?? null;
            if ($end !== null && preg_match('/^(.+) [-–] \S+$/u', $column, $a) === 1 && preg_match('/^(.+) [-–] \S+$/u', $end, $b) === 1 && $a[1] === $b[1]) {
                return [...$roles, 'start_on' => $column, 'due_on' => $end];
            }
        }

        return $dates === [] ? $roles : [...$roles, 'due_on' => $dates[0]];
    }

    /** monday's own columns that say nothing more than the rows do: the subitems' names, the item's id. */
    private function structural(string $column): bool
    {
        return MondayWords::subitems($column) || MondayWords::itemId($column);
    }

    /** @param  list<string>  $header */
    private function idColumn(array $header): ?string
    {
        return array_values(array_filter($header, MondayWords::itemId(...)))[0] ?? null;
    }

    /**
     * monday's own id when the board shows it, else a hash of the name (and the parent's): a changed
     * status or a move to another group is the same task again, not a new one. "file:" keeps these
     * apart from the API import's ids — the two ways do not merge into each other (ADR-0028).
     *
     * @param  array<string, int>  $used  ids given out, and how many equal names there were
     */
    private function id(string $board, ?string $parent, string $title, string $own, array &$used): string
    {
        if (preg_match('/^\d{6,20}$/', $own) === 1 && ! isset($used['file:'.$own])) {
            $used['file:'.$own] = 1;

            return 'file:'.$own;
        }
        $name = "{$parent}\n{$title}";
        $used[$name] = ($used[$name] ?? 0) + 1;

        return 'file:row:'.substr(hash('sha256', mb_strtolower($board)."\n{$name}\n{$used[$name]}"), 0, 24);
    }

    /**
     * "Anna Kiss, Béla Nagy" → person keys; an e-mail is kept as one (that is what matches by itself).
     *
     * @param  array<string, ImportedPerson>  $people
     * @return list<string>
     */
    private function people(string $cell, array &$people): array
    {
        $keys = [];
        foreach (FieldInference::list($cell) as $name) {
            $email = filter_var($name, FILTER_VALIDATE_EMAIL) === false ? null : mb_strtolower($name);
            $key = $email ?? 'name:'.$name;
            $people[$key] ??= new ImportedPerson($key, $name, $email);
            $keys[] = $key;
        }

        return array_values(array_unique($keys));
    }

    /** @return list<string> */
    private function column(MondaySheet $sheet, string $column): array
    {
        return array_column(array_column($sheet->items, 'cells'), $column);
    }

    /** @return list<array<string, string>> */
    private function subRows(MondaySheet $sheet): array
    {
        return array_merge([], ...array_column($sheet->items, 'subitems'));
    }

    private function sheet(Source $source): MondaySheet
    {
        if ($this->sheet === null || $this->source !== $source) {
            $this->sheet = MondaySheet::from(XlsxSheet::rows($source->bytes)) ?? throw ImportRefused::unreadable();
            $this->source = $source;
        }

        return $this->sheet;
    }
}
