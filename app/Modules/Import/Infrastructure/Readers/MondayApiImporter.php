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

    public function format(): string
    {
        return 'monday_api';
    }

    public function accepts(Source $source): bool
    {
        return str_starts_with($source->bytes, '{"monday":{');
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
        $board = json_decode($source->bytes, true)['monday'] ?? null;
        if (! is_array($board) || ! is_string($board['id'] ?? null)) {
            throw ImportRefused::unreadable();
        }
        $this->reset();
        foreach (self::rows($board['users'] ?? []) as $user) {
            $this->person($user);
        }
        $updates = (array) ($board['updates'] ?? []);
        $tasks = [];
        foreach (self::rows($board['items'] ?? []) as $item) {
            $tasks[] = $this->task($item, null, $updates);
            foreach (self::rows($item['subitems'] ?? []) as $sub) {
                $tasks[] = $this->task($sub, (string) $item['id'], $updates);
            }
        }
        if ($tasks === []) {
            throw ImportRefused::empty();
        }
        $this->source = $source;

        return $this->project = new ImportedProject(
            (string) ($board['name'] ?? ''), $board['id'], array_values(array_unique(array_filter((array) ($board['groups'] ?? []), fn ($g): bool => is_string($g) && $g !== ''))),
            array_values($this->fields), $this->people, $tasks,
            description: (string) ($board['description'] ?? ''), notices: $this->teams > 0 ? ['teams_unread' => $this->teams] : [],
        );
    }

    /** @phpstan-impure */
    private function reset(): void
    {
        $this->people = $this->fields = [];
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
        $attachments = array_map(fn (array $a): ImportedAttachment => new ImportedAttachment((string) $a['id'], (string) ($a['name'] ?? 'attachment'), 'monday'), self::rows($item['assets'] ?? []));
        foreach ($values as $i => $value) {
            $type = (string) ($value['type'] ?? '');
            $text = trim((string) ($value['text'] ?? ''));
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
                $this->field($value, $type, $text, $fields);
            }
            if ($i === $roles['status'] && ($value['is_done'] ?? false) === true) {
                // When the label was set is the closest monday has to "done at"; without it, when it was made.
                $completedAt = FieldInference::instant(self::string($value['updated_at'] ?? null)) ?? FieldInference::instant(self::string($item['created_at'] ?? null)) ?? gmdate('Y-m-d\TH:i:s\Z');
            }
        }

        return new ImportedTask(
            externalId: $id,
            title: trim((string) ($item['name'] ?? '')),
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
            comments: $this->comments(self::rows($updates[$id] ?? [])),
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
                if (($value['type'] ?? null) === $type && ($titled === null || $titled((string) ($value['column']['title'] ?? '')))) {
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
    private function field(array $value, string $type, string $text, array &$fields): void
    {
        $name = trim((string) ($value['column']['title'] ?? ''));
        if ($name === '' || in_array($type, self::NO_FIELD, true)) {
            return;
        }
        $label = self::string($value['label'] ?? null);
        [$as, $content] = match ($type) {
            'status' => ['select', $label ?? ''],
            'dropdown' => ['multi_select', array_values(array_filter(array_map(fn (array $v): ?string => self::string($v['label'] ?? null), self::rows($value['values'] ?? []))))],
            'numbers' => ['number', $text],
            'checkbox' => ['checkbox', ($value['checked'] ?? false) === true ? '1' : ''],
            'people' => ['person', $this->assigned($value)],
            'date' => ['date', (string) self::day($text)],
            default => ['text', $text !== '' ? $text : trim((string) ($value['related'] ?? $value['mirrored'] ?? $value['calculated'] ?? ''))],
        };
        if ($content === '' || $content === []) {
            return; // an empty column would only use up one of the project's fields
        }
        // The same title on the items and the subitems is one field, unless it is another kind of column there.
        $key = 'monday:'.mb_strtolower($name);
        if (isset($this->fields[$key]) && $this->fields[$key]->type !== $as) {
            $key .= ':'.$as;
        }
        $known = $this->fields[$key] ?? new ImportedField($key, $name, $as);
        if ($as === 'select' || $as === 'multi_select') {
            $color = $label === null ? null : LabelColor::nearest(self::string($value['label_style']['color'] ?? null));
            $known = new ImportedField($key, $name, $as, array_values(array_unique([...$known->options, ...(array) $content])), colors: [...($color === null ? [] : [(string) $label => $color]), ...$known->colors]);
        }
        $this->fields[$key] = $known;
        $fields[$key] ??= $content;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<string> person keys; a team is nobody here and is counted for the report
     */
    private function assigned(array $value): array
    {
        $keys = [];
        foreach (self::rows($value['persons_and_teams'] ?? []) as $entity) {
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
        $name = self::string($user['name'] ?? null) ?? $email ?? (string) $user['id'];
        $this->people[$key] ??= new ImportedPerson($key, $name, $email === null ? null : mb_strtolower($email));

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
            $text = trim((string) ($update['text_body'] ?? ''));
            $comments[] = $this->comment((string) $update['id'], $update, $text);
            $quoted = mb_strimwidth((string) strtok($text, "\n"), 0, 120, '…');
            foreach (self::rows($update['replies'] ?? []) as $reply) {
                $answer = trim((string) ($reply['text_body'] ?? ''));
                $comments[] = $this->comment('reply:'.$reply['id'], $reply, $answer === '' || $quoted === '' ? $answer : "> {$quoted}\n{$answer}");
            }
        }

        return array_values(array_filter($comments, fn (ImportedComment $c): bool => $c->text !== '')); // one that is only a file: the file comes anyway
    }

    /** @param  array<string, mixed>  $from */
    private function comment(string $id, array $from, string $text): ImportedComment
    {
        $creator = is_array($from['creator'] ?? null) && isset($from['creator']['id']) ? $from['creator'] : null;

        return new ImportedComment($id, $creator === null || $text === '' ? null : $this->person($creator), (string) ($creator['name'] ?? 'monday.com'), $text, FieldInference::instant(self::string($from['created_at'] ?? null)));
    }

    /**
     * What a file column holds that is not in monday's own store (Google Drive, Dropbox, a link).
     *
     * @return list<ImportedAttachment>
     */
    private function links(mixed $files): array
    {
        $links = [];
        foreach (self::rows($files) as $file) { // an uploaded file answers with an empty object here: it is among the item's assets
            $url = self::string($file['url'] ?? null);
            if (isset($file['file_id']) && $url !== null && preg_match('#^https?://#i', $url) === 1) {
                $links[] = new ImportedAttachment('link:'.$file['file_id'], self::string($file['name'] ?? null) ?? $url, 'external', $url);
            }
        }

        return $links;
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
