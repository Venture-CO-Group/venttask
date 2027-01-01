<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\Contracts\Importer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\Detection;
use App\Modules\Import\Domain\Model\ImportedAttachment;
use App\Modules\Import\Domain\Model\ImportedComment;
use App\Modules\Import\Domain\Model\ImportedField;
use App\Modules\Import\Domain\Model\ImportedPerson;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\Model\Source;

/**
 * The snapshot of a board taken through the API (ADR-0028). The API says what each column is, so
 * nothing is guessed: the first people column has the assignees, the first timeline (else date) the
 * dates, the status column its done state; every other column becomes a field.
 */
final class MondayApiImporter implements Importer
{
    /** Columns that are something else here (files, dependencies) or say nothing of their own. */
    private const NO_FIELD = ['name', 'subtasks', 'item_id', 'file', 'dependency', 'button', 'creation_log', 'last_updated', 'auto_number'];

    private ?Source $source = null;

    private ?ImportedProject $project = null;

    /** @var array<string, ImportedPerson> */
    private array $people = [];

    /** @var array<string, ImportedField> */
    private array $fields = [];

    private int $teams = 0;

    /** @var array<string, true> titles of formula columns: their values do not come */
    private array $formulas = [];

    /** @var array<string, array{id: string, name: string}> level and column id → the field it became */
    private array $columns = [];

    public function format(): string
    {
        return 'monday_api';
    }

    public function accepts(Source $source): bool
    {
        return $source->viaApi && str_starts_with($source->bytes, '{"monday":{');
    }

    public function detect(Source $source): Detection
    {
        $project = $this->read($source);

        return new Detection($this->format(), 'utf-8', null, count($project->tasks), array_map(fn (ImportedField $f): string => $f->name, $project->fields));
    }

    public function preview(Source $source, int $limit = 20): array
    {
        $project = $this->read($source);

        return ['columns' => ['name', 'section', 'assignee', 'due_on', 'completed'], 'rows' => array_map(fn (ImportedTask $t): array => [
            'name' => $t->title,
            'section' => (string) $t->section,
            'assignee' => implode(', ', array_map(fn (string $key): string => $project->people[$key]->name, $t->people())),
            'due_on' => (string) $t->dueOn,
            'completed' => $t->completed() ? '1' : '',
        ], array_slice($project->tasks, 0, $limit))];
    }

    public function read(Source $source, ?array $columns = null): ImportedProject
    {
        if ($this->project !== null && $this->source === $source) {
            return $this->project;
        }
        if (strlen($source->bytes) > TextFile::MAX_BYTES) {
            throw ImportRefused::tooLarge();
        }
        $board = json_decode($source->bytes, true)['monday'] ?? null;
        if (! is_array($board) || ! is_string($board['id'] ?? null)) {
            throw ImportRefused::unreadable();
        }
        array_walk_recursive($board, function (mixed &$value): void {
            if (is_string($value)) {
                $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value); // nothing a database takes
            }
        });
        $this->reset();
        foreach (self::entities($board['users'] ?? []) as $user) {
            $this->person($user);
        }
        $updates = (array) ($board['updates'] ?? []);
        $tasks = [];
        foreach (self::entities($board['items'] ?? []) as $item) {
            $tasks[] = $this->task($item, null, $updates);
            foreach (self::entities($item['subitems'] ?? []) as $sub) {
                $tasks[] = $this->task($sub, (string) $item['id'], $updates);
            }
        }
        if ($tasks === []) {
            throw ImportRefused::empty();
        }
        $this->source = $source;

        return $this->project = new ImportedProject(
            self::text($board['name'] ?? ''), $board['id'], array_values(array_unique(array_filter((array) ($board['groups'] ?? []), fn ($g): bool => is_string($g) && $g !== ''))),
            array_values($this->fields), $this->people, $tasks,
            description: self::text($board['description'] ?? ''), notices: array_filter(['teams_unread' => $this->teams, 'formulas_unread' => count($this->formulas)]),
        );
    }

    /** @phpstan-impure */
    private function reset(): void
    {
        $this->people = $this->fields = [];
        $this->columns = $this->formulas = [];
        $this->teams = 0;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $updates
     */
    private function task(array $item, ?string $parent, array $updates): ImportedTask
    {
        $id = (string) $item['id'];
        $values = self::rows($item['column_values'] ?? []);
        $roles = $this->roles($values);
        $fields = [];
        $assignees = [];
        $tags = [];
        $blockedBy = [];
        $notes = '';
        [$start, $due, $completedAt] = [null, null, null];
        $attachments = self::assets($item);
        foreach (self::entities($updates[$id] ?? []) as $update) {
            foreach ([$update, ...self::entities($update['replies'] ?? [])] as $one) {
                $attachments = [...$attachments, ...self::assets($one)];
            }
        }
        foreach ($values as $i => $value) {
            $type = self::text($value['type'] ?? '');
            $text = trim(self::text($value['text'] ?? ''));
            if ($type === 'dependency') {
                $blockedBy = [...$blockedBy, ...array_map(strval(...), array_filter((array) ($value['linked_item_ids'] ?? []), is_scalar(...)))];
            } elseif ($type === 'file') {
                $attachments = [...$attachments, ...$this->links($value['files'] ?? [])];
            } elseif ($i === $roles['people']) {
                $assignees = $this->assigned($value);
            } elseif ($i === $roles['dates']) {
                $start = $type === 'timeline' ? self::day($value['from'] ?? null) : null;
                $due = self::day($type === 'timeline' ? ($value['to'] ?? null) : $text);
            } elseif ($i === $roles['tags']) {
                $tags = FieldInference::list($text);
            } elseif ($i === $roles['notes']) {
                $notes = $text;
            } else {
                $this->field($value, $type, $text, $parent !== null, $fields);
            }
            if ($i === $roles['status'] && ($value['is_done'] ?? false) === true) {
                // When the label was set is the closest monday has to "done at"; without it, when it was made.
                $completedAt = FieldInference::instant(self::string($value['updated_at'] ?? null)) ?? FieldInference::instant(self::string($item['created_at'] ?? null)) ?? gmdate('Y-m-d\TH:i:s\Z');
            }
        }

        return new ImportedTask(
            externalId: $id,
            title: trim(self::text($item['name'] ?? '')),
            notes: $notes,
            section: $parent === null ? self::string($item['group']['title'] ?? null) : null,
            parentExternalId: $parent,
            assigneeKey: $assignees[0] ?? null,
            startOn: $start,
            dueOn: $due,
            completedAt: $completedAt,
            createdAt: FieldInference::instant(self::string($item['created_at'] ?? null)),
            tags: $tags,
            fields: $fields,
            blockedBy: array_values(array_unique($blockedBy)),
            comments: $this->comments(self::entities($updates[$id] ?? [])),
            attachments: $attachments,
            coAssigneeKeys: array_slice($assignees, 1),
        );
    }

    /**
     * Which column has which role; every item of a board has the same columns in the same order.
     *
     * @param  list<array<string, mixed>>  $values
     * @return array{people: int|null, dates: int|null, status: int|null, tags: int|null, notes: int|null}
     */
    private function roles(array $values): array
    {
        $first = function (string $type, ?\Closure $titled = null) use ($values): ?int {
            foreach ($values as $i => $value) {
                if (($value['type'] ?? null) === $type && ($titled === null || $titled(self::text($value['column']['title'] ?? '')))) {
                    return $i;
                }
            }

            return null;
        };

        return [
            'people' => $first('people'), 'dates' => $first('timeline') ?? $first('date'), 'tags' => $first('tags'),
            'status' => $first('status', MondayWords::status(...)) ?? $first('status'), // "Priority" may stand before "Status"
            'notes' => $first('long_text', MondayWords::notes(...)),
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<string, string|list<string>>  $fields  filled
     */
    private function field(array $value, string $type, string $text, bool $sub, array &$fields): void
    {
        $name = trim(self::text($value['column']['title'] ?? ''));
        if ($name === '' || in_array($type, self::NO_FIELD, true)) {
            return;
        }
        if ($type === 'formula') {
            $this->formulas[$name] = true;

            return;
        }
        $label = self::string($value['label'] ?? null);
        [$as, $content] = match ($type) {
            'status' => ['select', $label ?? ''],
            'dropdown' => ['multi_select', array_values(array_filter(array_map(fn (array $v): ?string => self::string($v['label'] ?? null), self::rows($value['values'] ?? []))))],
            'numbers', 'rating' => ['number', $text],
            'checkbox' => ['checkbox', ($value['checked'] ?? false) === true ? '1' : ''],
            'people' => ['person', $this->assigned($value)],
            'date' => ['date', (string) self::day($text)],
            default => ['text', $text !== '' ? $text : trim(self::text($value['related'] ?? $value['mirrored'] ?? ''))],
        };
        if ($content === '' || $content === []) {
            return; // an empty column would only use up one of the project's fields
        }
        [$key, $name] = $this->key(($sub ? 'sub:' : '').($value['id'] ?? $name), $name, $as, $sub);
        $known = $this->fields[$key] ?? new ImportedField($key, $name, $as);
        if ($as === 'select' || $as === 'multi_select') {
            $color = $label === null ? null : LabelColor::nearest(self::string($value['label_style']['color'] ?? null));
            $known = new ImportedField($key, $name, $as, array_values(array_unique([...$known->options, ...(array) $content])), colors: $known->colors + ($color === null ? [] : [(string) $label => $color]));
        }
        $this->fields[$key] = $known;
        $fields[$key] = $content;
    }

    /**
     * The same title on the items and the subitems is one field, unless it is another kind of column
     * there; two columns of one title on the same level are two fields.
     *
     * @return array{0: string, 1: string} key and name
     */
    private function key(string $column, string $name, string $type, bool $sub): array
    {
        if (isset($this->columns[$column])) {
            return [$this->columns[$column]['id'], $this->columns[$column]['name']];
        }
        for ($n = 1; ; $n++) {
            $title = $n === 1 ? $name : "{$name} ({$n})";
            $key = 'monday:'.mb_strtolower($title);
            $taken = array_filter($this->columns, fn (array $c, string $id): bool => $c['id'] === $key && str_starts_with($id, 'sub:') === $sub, ARRAY_FILTER_USE_BOTH);
            if ($taken === [] && (! isset($this->fields[$key]) || $this->fields[$key]->type === $type)) {
                $this->columns[$column] = ['id' => $key, 'name' => $title];

                return [$key, $title];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<string> person keys; a team is nobody here and is counted for the report
     */
    private function assigned(array $value): array
    {
        $keys = [];
        foreach (self::entities($value['persons_and_teams'] ?? []) as $entity) {
            if (($entity['kind'] ?? null) === 'team') {
                $this->teams++;
            } elseif (($entity['kind'] ?? null) === 'person') {
                $keys[] = $this->person(['id' => (string) $entity['id']]);
            }
        }

        return array_values(array_unique($keys));
    }

    /** @param  array<string, mixed>  $user */
    private function person(array $user): string
    {
        $key = 'monday:'.$user['id'];
        $email = self::string($user['email'] ?? null);
        $name = self::string($user['name'] ?? null);
        $known = $this->people[$key] ?? null;
        // Seen only by id so far: whoever says more (the author of a comment) completes it.
        if ($known === null || ($known->name === (string) $user['id'] && $name !== null)) {
            $this->people[$key] = new ImportedPerson($key, $name ?? $email ?? (string) $user['id'], $email === null ? $known?->email : mb_strtolower($email));
        }

        return $key;
    }

    /**
     * An update and its replies, oldest first. A reply begins with the line it answers: comments are not nested here.
     *
     * @param  list<array<string, mixed>>  $updates
     * @return list<ImportedComment>
     */
    private function comments(array $updates): array
    {
        $comments = [];
        foreach (array_reverse($updates) as $update) {
            $text = trim(self::text($update['text_body'] ?? ''));
            $comments[] = $this->comment((string) $update['id'], $update, $text);
            $quoted = mb_strimwidth((string) strtok($text, "\n"), 0, 120, '…');
            foreach (self::entities($update['replies'] ?? []) as $reply) {
                $answer = trim(self::text($reply['text_body'] ?? ''));
                $comments[] = $this->comment('reply:'.$reply['id'], $reply, $answer === '' || $quoted === '' ? $answer : "> {$quoted}\n{$answer}");
            }
        }

        return array_values(array_filter($comments, fn (ImportedComment $c): bool => $c->text !== '')); // one that is only a file: the file comes anyway
    }

    /** @param  array<string, mixed>  $from */
    private function comment(string $id, array $from, string $text): ImportedComment
    {
        $creator = self::entities([$from['creator'] ?? null])[0] ?? null;

        return new ImportedComment($id, $creator === null || $text === '' ? null : $this->person($creator), self::text($creator['name'] ?? 'monday.com'), $text, FieldInference::instant(self::string($from['created_at'] ?? null)));
    }

    /**
     * What a file column holds that is not in monday's own store (Google Drive, Dropbox, a link).
     *
     * @return list<ImportedAttachment>
     */
    private function links(mixed $files): array
    {
        $links = [];
        foreach (self::rows($files) as $file) {
            $id = self::id($file['file_id'] ?? $file['doc_id'] ?? $file['invalid_id'] ?? null); // an uploaded file answers with an empty object here: it is among the item's assets
            $url = self::string($file['url'] ?? $file['doc_url'] ?? null);
            $url = $url !== null && preg_match('#^https?://#i', $url) === 1 ? $url : null;
            if ($id !== null && ! isset($file['invalid_id'])) {
                $links[] = new ImportedAttachment('link:'.$id, self::string($file['name'] ?? null) ?? $url ?? 'monday.com', 'external', $url);
            } elseif ($id !== null) {
                $links[] = new ImportedAttachment($id, self::string($file['invalid_name'] ?? null) ?? 'attachment', 'external'); // gone at monday: the report counts it
            }
        }

        return $links;
    }

    /**
     * @param  array<string, mixed>  $of  an item, an update or a reply
     * @return list<ImportedAttachment>
     */
    private static function assets(array $of): array
    {
        return array_map(fn (array $a): ImportedAttachment => new ImportedAttachment((string) $a['id'], self::string($a['name'] ?? null) ?? 'attachment', 'monday'), self::entities($of['assets'] ?? []));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** An id as monday gives them: short, and nothing that is not one. */
    private static function id(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/\A[\w.:-]{1,64}\z/', (string) $value) === 1 ? (string) $value : null;
    }

    /** @return list<array<string, mixed>> the rows that have an id */
    private static function entities(mixed $value): array
    {
        return array_values(array_filter(self::rows($value), fn (array $row): bool => self::id($row['id'] ?? null) !== null));
    }

    private static function day(mixed $value): ?string
    {
        return is_string($value) ? FieldInference::date(substr($value, 0, 10)) : null;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter((array) $value, is_array(...)));
    }
}
