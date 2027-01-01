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
use App\Modules\Import\Domain\Model\ImportedTimeEntry;
use App\Modules\Import\Domain\Model\Source;
use JsonException;

/**
 * Asana's project JSON export (spec 11.1 A, the recommended one): typed custom fields, nested
 * subtasks at any depth, ids, multi-homing. People carry no e-mail here — matching by name.
 */
final class AsanaJsonImporter implements Importer
{
    private const FIELD_TYPES = ['enum' => 'select', 'multi_enum' => 'multi_select', 'number' => 'number', 'text' => 'text', 'date' => 'date', 'people' => 'person'];

    public function format(): string
    {
        return 'asana_json';
    }

    public function accepts(Source $source): bool
    {
        $head = ltrim(substr($source->bytes, 0, 4096), "\xEF\xBB\xBF \t\r\n");

        return str_starts_with($head, '{') && str_contains($head, '"data"') && str_contains($head, '"gid"');
    }

    public function detect(Source $source): Detection
    {
        $tasks = $this->flatten($this->decode($source));

        return new Detection($this->format(), str_starts_with($source->bytes, "\xEF\xBB\xBF") ? 'utf-8-bom' : 'utf-8', null, count($tasks), $this->columns($tasks));
    }

    public function preview(Source $source, int $limit = 20): array
    {
        $tasks = array_slice($this->flatten($this->decode($source)), 0, $limit);

        // Field keys, not words: the wizard names them in the reader's language (import.preview.*).
        return ['columns' => ['name', 'section', 'assignee', 'due_on', 'completed'], 'rows' => array_map(fn (array $t): array => [
            'name' => (string) ($t['name'] ?? ''),
            'section' => (string) ($this->section($t, null) ?? ''),
            'assignee' => (string) ($t['assignee']['name'] ?? ''),
            'due_on' => (string) ($t['due_on'] ?? ''),
            'completed' => ($t['completed'] ?? false) ? '1' : '', // a flag; the wizard says it in the reader's language
        ], $tasks)];
    }

    public function read(Source $source, ?array $columns = null): ImportedProject
    {
        $raw = $this->flatten($this->decode($source));
        if ($raw === []) {
            throw ImportRefused::empty();
        }
        [$projectId, $projectName] = $this->mainProject($raw);

        $people = [];
        $person = function (mixed $user) use (&$people): ?string {
            if (! is_array($user) || ! is_string($user['gid'] ?? null)) {
                return null;
            }
            $email = is_string($user['email'] ?? null) && $user['email'] !== '' ? mb_strtolower($user['email']) : null;
            $key = 'asana:'.$user['gid'];
            $people[$key] ??= new ImportedPerson($key, (string) ($user['name'] ?? $email ?? $user['gid']), $email);

            return $key;
        };

        $fields = [];
        $sections = [];
        $tasks = [];
        foreach ($raw as $t) {
            $section = $this->section($t, $projectId);
            if ($section !== null && ! in_array($section, $sections, true)) {
                $sections[] = $section;
            }
            $values = [];
            $estimate = null;
            foreach ((array) ($t['custom_fields'] ?? []) as $cf) {
                // M6.4 T5: Asana's time tracking "Estimated time" is a number field shown as a duration
                // (minutes): it becomes the task's estimate, not a custom field.
                if (is_array($cf) && ($cf['representation_type'] ?? null) === 'duration') {
                    $estimate ??= is_numeric($cf['number_value'] ?? null) ? max(0, (int) round((float) $cf['number_value'])) : null;

                    continue;
                }
                [$field, $value] = $this->customField($cf, $person);
                if ($field === null) {
                    continue;
                }
                $known = $fields[$field->key] ?? $field;
                if ($known->type === 'select' || $known->type === 'multi_select') {
                    $known = new ImportedField($known->key, $known->name, $known->type, array_values(array_unique([...$known->options, ...(array) ($value ?? [])])));
                }
                $fields[$field->key] = $known;
                if ($value !== null && $value !== '' && $value !== []) {
                    $values[$field->key] = $value;
                }
            }
            $otherProjects = [];
            foreach ((array) ($t['projects'] ?? []) as $p) {
                if (is_array($p) && ($p['gid'] ?? null) !== $projectId && is_string($p['name'] ?? null)) {
                    $otherProjects[] = $p['name'];
                }
            }
            $tasks[] = new ImportedTask(
                externalId: (string) $t['gid'],
                title: trim((string) ($t['name'] ?? '')),
                notes: (string) ($t['notes'] ?? ''),
                section: $section,
                parentExternalId: is_string($t['parent']['gid'] ?? null) ? $t['parent']['gid'] : ($t['__parent'] ?? null),
                assigneeKey: $person($t['assignee'] ?? null),
                followerKeys: array_values(array_filter(array_map($person, (array) ($t['followers'] ?? [])))),
                startOn: FieldInference::date((string) ($t['start_on'] ?? '')),
                dueOn: FieldInference::date((string) ($t['due_on'] ?? '')),
                dueAt: FieldInference::instant(is_string($t['due_at'] ?? null) ? $t['due_at'] : null),
                completedAt: ($t['completed'] ?? false) ? (FieldInference::instant(is_string($t['completed_at'] ?? null) ? $t['completed_at'] : null) ?? FieldInference::instant(is_string($t['modified_at'] ?? null) ? $t['modified_at'] : null)) : null,
                createdAt: FieldInference::instant(is_string($t['created_at'] ?? null) ? $t['created_at'] : null),
                tags: array_values(array_filter(array_map(fn ($tag): ?string => is_array($tag) && is_string($tag['name'] ?? null) ? $tag['name'] : null, (array) ($t['tags'] ?? [])))),
                fields: $values,
                blockedBy: array_values(array_filter(array_map(fn ($d): ?string => is_array($d) && is_string($d['gid'] ?? null) ? $d['gid'] : null, (array) ($t['dependencies'] ?? [])))),
                otherProjects: $otherProjects,
                milestone: ($t['resource_subtype'] ?? null) === 'milestone',
                approval: ($t['resource_subtype'] ?? null) === 'approval',
                approvalStatus: ($t['resource_subtype'] ?? null) === 'approval'
                    ? (in_array($t['approval_status'] ?? null, ['pending', 'approved', 'changes_requested', 'rejected'], true) ? (string) $t['approval_status'] : 'pending')
                    : null,
                estimateMinutes: $estimate,
                // M6.4 T5: the time tracking entries (a snapshot through the API; an export file has them under their API name).
                timeEntries: array_values(array_filter(array_map(fn ($e): ?ImportedTimeEntry => is_array($e) && is_string($e['gid'] ?? null) && is_numeric($e['duration_minutes'] ?? null)
                    && (int) $e['duration_minutes'] > 0 && FieldInference::date((string) ($e['entered_on'] ?? '')) !== null
                    ? new ImportedTimeEntry($e['gid'], $person($e['created_by'] ?? null), (int) $e['duration_minutes'], (string) FieldInference::date((string) $e['entered_on']))
                    : null, (array) ($t['__time_entries'] ?? $t['time_tracking_entries'] ?? [])))),
                // Only in a snapshot taken through the API (M4.3): the export files carry neither.
                comments: array_values(array_filter(array_map(fn ($c): ?ImportedComment => is_array($c) && is_string($c['gid'] ?? null) ? new ImportedComment(
                    $c['gid'], $person($c['created_by'] ?? null), (string) ($c['created_by']['name'] ?? 'Asana'), (string) ($c['text'] ?? ''), FieldInference::instant(is_string($c['created_at'] ?? null) ? $c['created_at'] : null),
                ) : null, (array) ($t['__comments'] ?? [])))),
                attachments: array_values(array_filter(array_map(fn ($a): ?ImportedAttachment => is_array($a) && is_string($a['gid'] ?? null) ? new ImportedAttachment(
                    $a['gid'], (string) ($a['name'] ?? 'attachment'), (string) ($a['host'] ?? 'external'), is_string($a['view_url'] ?? null) ? $a['view_url'] : null,
                ) : null, (array) ($t['__attachments'] ?? [])))),
            );
        }

        return new ImportedProject($projectName, $projectId, $sections, array_values($fields), $people, Ordering::parentsFirst($tasks),
            description: is_string($notes = $this->decode($source)['project']['notes'] ?? null) ? $notes : ''); // only an API snapshot has it
    }

    /** @return array<string, mixed> */
    private function decode(Source $source): array
    {
        [$text] = TextFile::decode($source->bytes);
        try {
            $json = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ImportRefused::unreadable();
        }
        if (! is_array($json) || ! is_array($json['data'] ?? null)) {
            throw ImportRefused::unreadable();
        }

        return $json;
    }

    /**
     * Every task once, nested subtasks pulled up with their parent noted; the fullest copy wins.
     *
     * @param  array<string, mixed>  $json
     * @return list<array<string, mixed>>
     */
    private function flatten(array $json): array
    {
        $byGid = [];
        $walk = function (array $list, ?string $parent) use (&$walk, &$byGid): void {
            foreach ($list as $t) {
                if (! is_array($t) || ! is_string($t['gid'] ?? null)) {
                    continue;
                }
                $t['__parent'] = $parent;
                // A task can appear twice (nested under its parent, and on its own): a field empty
                // in one copy is taken from the other.
                $known = $byGid[$t['gid']] ?? [];
                foreach ($t as $key => $value) {
                    if (! array_key_exists($key, $known) || $known[$key] === null || $known[$key] === [] || $known[$key] === '') {
                        $known[$key] = $value;
                    }
                }
                $byGid[$t['gid']] = $known;
                $walk((array) ($t['subtasks'] ?? []), $t['gid']);
            }
        };
        $walk($json['data'], null);

        return array_values($byGid);
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @return array{0: string|null, 1: string}
     */
    private function mainProject(array $tasks): array
    {
        $count = [];
        $names = [];
        foreach ($tasks as $t) {
            foreach ((array) ($t['projects'] ?? []) as $p) {
                if (is_array($p) && is_string($p['gid'] ?? null)) {
                    $count[$p['gid']] = ($count[$p['gid']] ?? 0) + 1;
                    $names[$p['gid']] = (string) ($p['name'] ?? '');
                }
            }
        }
        arsort($count);
        $gid = array_key_first($count);

        return [$gid === null ? null : (string) $gid, $gid === null ? 'Asana' : $names[$gid]];
    }

    /** @param  array<string, mixed>  $t */
    private function section(array $t, ?string $projectId): ?string
    {
        foreach ((array) ($t['memberships'] ?? []) as $m) {
            if (is_array($m) && is_string($m['section']['name'] ?? null) && ($projectId === null || ($m['project']['gid'] ?? null) === $projectId)) {
                return $m['section']['name'];
            }
        }

        return null;
    }

    /** @return array{0: ImportedField|null, 1: string|list<string>|null} */
    private function customField(mixed $cf, callable $person): array
    {
        if (! is_array($cf) || ! is_string($cf['gid'] ?? null)) {
            return [null, null];
        }
        $subtype = (string) ($cf['resource_subtype'] ?? $cf['type'] ?? 'text');
        $type = self::FIELD_TYPES[$subtype] ?? 'text';
        $field = new ImportedField('asana:'.$cf['gid'], (string) ($cf['name'] ?? $cf['gid']), $type);
        $value = match ($type) {
            'select' => is_string($cf['enum_value']['name'] ?? null) ? $cf['enum_value']['name'] : null,
            'multi_select' => array_values(array_filter(array_map(fn ($o): ?string => is_array($o) && is_string($o['name'] ?? null) ? $o['name'] : null, (array) ($cf['multi_enum_values'] ?? [])))),
            'number' => is_numeric($cf['number_value'] ?? null) ? (string) $cf['number_value'] : null,
            'date' => FieldInference::date((string) ($cf['date_value']['date'] ?? '')),
            'person' => array_values(array_filter(array_map($person, (array) ($cf['people_value'] ?? [])))),
            default => is_string($cf['text_value'] ?? null) ? $cf['text_value'] : (is_string($cf['display_value'] ?? null) ? $cf['display_value'] : null),
        };

        return [$field, $value];
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @return list<string>
     */
    private function columns(array $tasks): array
    {
        $keys = [];
        foreach (array_slice($tasks, 0, 50) as $t) {
            foreach (array_keys($t) as $key) {
                if (! str_starts_with((string) $key, '__')) {
                    $keys[$key] = true;
                }
            }
        }

        return array_keys($keys);
    }
}
