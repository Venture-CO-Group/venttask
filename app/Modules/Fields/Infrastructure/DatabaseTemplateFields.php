<?php

declare(strict_types=1);

namespace App\Modules\Fields\Infrastructure;

use App\Modules\Fields\Application\Actions\ManageFields;
use App\Modules\Fields\Domain\Contracts\TemplateFields;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseTemplateFields implements TemplateFields
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function snapshot(?string $projectId, array $taskIds): array
    {
        $fields = [];
        $refOf = [];
        $optionName = [];
        if ($projectId !== null) {
            $rows = $this->db->table('custom_fields')->where('project_id', $projectId)->whereNull('deleted_at')->where('type', '!=', 'person')
                ->orderBy('position')->orderBy('id')->get(['id', 'name', 'type', 'show_on_cards']);
            $options = $this->db->table('custom_field_options')->whereIn('field_id', $rows->pluck('id')->all())->whereNull('deleted_at')
                ->orderBy('position')->orderBy('id')->get(['id', 'field_id', 'name', 'color'])->groupBy(fn (object $o): string => trim((string) $o->field_id));
            foreach ($rows as $i => $row) {
                $id = trim((string) $row->id);
                $refOf[$id] = 'f'.($i + 1);
                foreach ($options[$id] ?? [] as $o) {
                    $optionName[trim((string) $o->id)] = (string) $o->name;
                }
                $fields[] = [
                    'ref' => $refOf[$id], 'id' => $id, 'name' => (string) $row->name, 'type' => (string) $row->type, 'show_on_cards' => (bool) $row->show_on_cards,
                    'options' => array_values(array_map(fn (object $o): array => ['name' => (string) $o->name, 'color' => (string) $o->color], ($options[$id] ?? collect())->all())),
                ];
            }
        }

        $tasks = [];
        $labels = [];
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            $rows = $this->db->table('task_labels')->join('labels', 'labels.id', '=', 'task_labels.label_id')
                ->whereIn('task_labels.task_id', $chunk)->whereNull('labels.deleted_at')->orderBy('labels.name')
                ->get(['task_labels.task_id', 'labels.name', 'labels.color']);
            foreach ($rows as $row) {
                $tasks[trim((string) $row->task_id)]['labels'][] = (string) $row->name;
                $labels[mb_strtolower((string) $row->name)] = ['name' => (string) $row->name, 'color' => (string) $row->color];
            }
            if ($refOf === []) {
                continue;
            }
            $values = $this->db->table('task_field_values')->whereIn('task_id', $chunk)->whereIn('field_id', array_keys($refOf))
                ->orderBy('id')->get(['task_id', 'field_id', 'value_text', 'value_number', 'value_date', 'value_bool', 'option_id']);
            foreach ($values->groupBy(fn (object $v): string => trim((string) $v->task_id).'|'.trim((string) $v->field_id)) as $group) {
                $first = $group->first();
                $field = trim((string) $first->field_id);
                $value = ['field' => $refOf[$field]];
                if ($first->option_id !== null) {
                    $value['options'] = array_values(array_filter($group->map(fn (object $v): ?string => $optionName[trim((string) $v->option_id)] ?? null)->all()));
                } elseif ($first->value_number !== null) {
                    $value['number'] = (float) $first->value_number;
                } elseif ($first->value_date !== null) {
                    $value['date'] = substr((string) $first->value_date, 0, 10);
                } elseif ($first->value_bool !== null) {
                    $value['bool'] = (bool) $first->value_bool;
                } elseif ($first->value_text !== null) {
                    $value['text'] = (string) $first->value_text;
                } else {
                    continue;
                }
                $tasks[trim((string) $first->task_id)]['values'][] = $value;
            }
        }
        foreach ($tasks as $id => $t) {
            $tasks[$id] = ['labels' => $t['labels'] ?? [], 'values' => $t['values'] ?? []];
        }

        return ['fields' => $fields, 'labels' => array_values($labels), 'tasks' => $tasks];
    }

    public function apply(WorkspaceContext $context, ?string $projectId, array $fields, array $labels, array $assignments, bool $createFields): array
    {
        // Labels: by name, case-insensitive; only the ones some task carries.
        $wanted = [];
        foreach ($assignments as $a) {
            foreach ($a['labels'] as $name) {
                $wanted[mb_strtolower($name)] = $name;
            }
        }
        $colors = [];
        foreach ($labels as $label) {
            $colors[mb_strtolower($label['name'])] = $label['color'];
        }
        $labelIds = [];
        $created = [];
        if ($wanted !== []) {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:labels:'.$context->workspaceId]);
            $existing = $this->db->table('labels')->whereNull('deleted_at')->get(['id', 'name'])
                ->mapWithKeys(fn (object $l): array => [mb_strtolower((string) $l->name) => trim((string) $l->id)])->all();
            foreach ($wanted as $key => $name) {
                if (! isset($existing[$key])) {
                    $existing[$key] = (string) Str::ulid();
                    $this->db->table('labels')->insert(['id' => $existing[$key], 'workspace_id' => $context->workspaceId, 'name' => $name, 'color' => $colors[$key] ?? 'task', 'created_by' => $context->sub, 'created_at' => now(), 'updated_at' => now()]);
                    $created[] = $existing[$key];
                }
                $labelIds[$key] = $existing[$key];
            }
        }

        // Fields: by name and type in the project.
        $fieldIds = [];
        $optionIds = [];
        $types = [];
        if ($projectId !== null && $fields !== []) {
            $current = $this->db->table('custom_fields')->where('project_id', $projectId)->whereNull('deleted_at')->orderBy('position')->get(['id', 'name', 'type', 'position']);
            $last = $current->last()?->position;
            $count = $current->count();
            foreach ($fields as $field) {
                $match = $current->first(fn (object $f): bool => mb_strtolower((string) $f->name) === mb_strtolower($field['name']) && $f->type === $field['type']);
                if ($match !== null) {
                    $id = trim((string) $match->id);
                } elseif ($createFields && $count < ManageFields::MAX_PER_PROJECT) {
                    $id = (string) Str::ulid();
                    $last = FractionalIndex::between($last === null ? null : (string) $last, null);
                    $this->db->table('custom_fields')->insert([
                        'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'name' => $field['name'], 'type' => $field['type'],
                        'position' => $last, 'show_on_cards' => $field['show_on_cards'], 'created_by' => $context->sub, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $count++;
                } else {
                    continue;
                }
                $fieldIds[$field['ref']] = $id;
                $types[$field['ref']] = $field['type'];
                $optionIds[$field['ref']] = $this->options($context, $id, $field['options'], $createFields);
            }
        }

        $tagRows = [];
        $valueRows = [];
        $now = now();
        foreach ($assignments as $taskId => $a) {
            foreach (array_unique(array_map('mb_strtolower', $a['labels'])) as $key) {
                if (isset($labelIds[$key])) {
                    $tagRows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'label_id' => $labelIds[$key], 'created_at' => $now];
                }
            }
            foreach ($a['values'] as $value) {
                $ref = $value['field'];
                if (! isset($fieldIds[$ref])) {
                    continue;
                }
                $base = ['workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'field_id' => $fieldIds[$ref], 'value_text' => null, 'value_number' => null, 'value_date' => null, 'value_bool' => null, 'option_id' => null, 'created_at' => $now, 'updated_at' => $now];
                $rows = match ($types[$ref]) {
                    'select', 'multi_select' => array_map(fn (string $o): array => ['option_id' => $optionIds[$ref][$o]], array_values(array_filter(array_slice($value['options'] ?? [], 0, $types[$ref] === 'select' ? 1 : 50), fn ($o): bool => is_string($o) && isset($optionIds[$ref][$o])))),
                    'number' => isset($value['number']) ? [['value_number' => $value['number']]] : [],
                    'date' => isset($value['date']) ? [['value_date' => $value['date']]] : [],
                    'checkbox' => ($value['bool'] ?? false) === true ? [['value_bool' => true]] : [],
                    default => isset($value['text']) ? [['value_text' => mb_substr((string) $value['text'], 0, 2000)]] : [],
                };
                foreach ($rows as $row) {
                    $valueRows[] = [...$base, ...$row, 'id' => (string) Str::ulid()];
                }
            }
        }
        foreach (array_chunk($tagRows, 500) as $chunk) {
            $this->db->table('task_labels')->insert($chunk);
        }
        foreach (array_chunk($valueRows, 500) as $chunk) {
            $this->db->table('task_field_values')->insert($chunk);
        }

        return ['labels' => $created, 'fields' => $fieldIds];
    }

    public function forget(WorkspaceContext $context, array $labelIds): void
    {
        if ($labelIds !== []) {
            $this->db->table('task_labels')->whereIn('label_id', $labelIds)->delete();
            $this->db->table('labels')->whereIn('id', $labelIds)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * The field's options by name; missing ones are added when allowed.
     *
     * @param  list<array{name: string, color: string}>  $wanted
     * @return array<string, string> name → option id
     */
    private function options(WorkspaceContext $context, string $fieldId, array $wanted, bool $add): array
    {
        $known = $this->db->table('custom_field_options')->where('field_id', $fieldId)->whereNull('deleted_at')->orderBy('position')->get(['id', 'name', 'position']);
        $map = $known->mapWithKeys(fn (object $o): array => [(string) $o->name => trim((string) $o->id)])->all();
        $last = $known->last()?->position;
        foreach ($add ? $wanted : [] as $option) {
            if (isset($map[$option['name']]) || count($map) >= ManageFields::MAX_OPTIONS) {
                continue;
            }
            $last = FractionalIndex::between($last === null ? null : (string) $last, null);
            $map[$option['name']] = (string) Str::ulid();
            $this->db->table('custom_field_options')->insert(['id' => $map[$option['name']], 'workspace_id' => $context->workspaceId, 'field_id' => $fieldId, 'name' => $option['name'], 'color' => $option['color'], 'position' => $last, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $map;
    }
}
