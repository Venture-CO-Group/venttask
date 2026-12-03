<?php

declare(strict_types=1);

namespace App\Modules\Fields\Infrastructure;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Fields\Domain\Contracts\WorkspaceCopies;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseWorkspaceCopies implements WorkspaceCopies
{
    /** A label created by a copy takes the palette's hues in turn, as an imported one. */
    private const COLORS = ['task', 'mail', 'support', 'pay', 'sign', 'sec'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly Billing $billing,
    ) {}

    public function read(string $taskId, array $projectIds): array
    {
        $labels = $this->db->table('task_labels')->join('labels', 'labels.id', '=', 'task_labels.label_id')
            ->where('task_labels.task_id', $taskId)->whereNull('labels.deleted_at')->orderBy('labels.name')
            ->pluck('labels.name')->map(fn ($n): string => (string) $n)->values()->all();

        $rows = $this->db->table('task_field_values as v')->join('custom_fields as f', 'f.id', '=', 'v.field_id')
            ->leftJoin('custom_field_options as o', function ($join): void {
                $join->on('o.id', '=', 'v.option_id')->whereNull('o.deleted_at');
            })
            ->where('v.task_id', $taskId)->whereNull('f.deleted_at')->whereIn('f.project_id', $projectIds)
            ->orderBy('f.position')->orderBy('f.id')->orderBy('o.position')
            ->get(['f.id as field_id', 'f.name', 'f.type', 'v.value_text', 'v.value_number', 'v.value_date', 'v.value_bool', 'v.value_sub', 'o.name as option']);

        $fields = [];
        foreach ($rows as $row) {
            $key = (string) $row->field_id;
            $fields[$key] ??= ['name' => (string) $row->name, 'type' => (string) $row->type, 'text' => null, 'number' => null, 'date' => null, 'bool' => null, 'subs' => [], 'options' => []];
            $fields[$key]['text'] ??= $row->value_text === null ? null : (string) $row->value_text;
            $fields[$key]['number'] ??= $row->value_number === null ? null : (float) $row->value_number;
            $fields[$key]['date'] ??= $row->value_date === null ? null : substr((string) $row->value_date, 0, 10);
            $fields[$key]['bool'] ??= $row->value_bool === null ? null : (bool) $row->value_bool;
            if ($row->value_sub !== null) {
                $fields[$key]['subs'][] = (string) $row->value_sub;
            }
            if ($row->option !== null) {
                $fields[$key]['options'][] = (string) $row->option;
            }
        }

        return ['labels' => $labels, 'fields' => array_values($fields)];
    }

    public function write(WorkspaceContext $context, string $taskId, ?string $projectId, array $extras, bool $createLabels, callable $personAllowed): array
    {
        $skippedLabels = $this->labels($context, $taskId, $extras['labels'], $createLabels);
        $skippedFields = [];
        if ($extras['fields'] === []) {
            return ['labels' => $skippedLabels, 'fields' => []];
        }
        // Fields belong to a project; and a workspace whose plan has no custom fields gets no values
        // (as SetFieldValue): they would be data nobody there can see.
        if ($projectId === null || ! $this->billing->entitlementsFor((string) $context->workspaceId)->enabled('custom_fields.enabled')) {
            return ['labels' => $skippedLabels, 'fields' => array_values(array_unique(array_column($extras['fields'], 'name')))];
        }

        $defs = $this->db->table('custom_fields')->where('project_id', $projectId)->whereNull('deleted_at')->orderBy('position')->get(['id', 'name', 'type']);
        foreach ($extras['fields'] as $value) {
            $def = $defs->first(fn (object $f): bool => mb_strtolower((string) $f->name) === mb_strtolower($value['name']) && (string) $f->type === $value['type']);
            $rows = $def === null ? null : $this->rows((string) $def->id, $value, $personAllowed);
            if ($def === null || $rows === null) {
                $skippedFields[] = $value['name'];

                continue;
            }
            foreach ($rows as $row) {
                $this->db->table('task_field_values')->insert([...$row, 'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'field_id' => (string) $def->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return ['labels' => $skippedLabels, 'fields' => array_values(array_unique($skippedFields))];
    }

    /**
     * @param  list<string>  $names
     * @return list<string> the names left out
     */
    private function labels(WorkspaceContext $context, string $taskId, array $names, bool $create): array
    {
        if ($names === []) {
            return [];
        }
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:labels:'.$context->workspaceId]);
        $existing = $this->db->table('labels')->whereNull('deleted_at')->get(['id', 'name'])
            ->mapWithKeys(fn (object $l): array => [mb_strtolower((string) $l->name) => (string) $l->id])->all();
        $count = count($existing);
        $skipped = [];
        foreach ($names as $name) {
            $key = mb_strtolower($name);
            if (! isset($existing[$key])) {
                if (! $create) {
                    $skipped[] = $name;

                    continue;
                }
                $existing[$key] = (string) Str::ulid();
                $color = self::COLORS[$count++ % count(self::COLORS)];
                $this->db->table('labels')->insert(['id' => $existing[$key], 'workspace_id' => $context->workspaceId, 'name' => mb_substr($name, 0, 64), 'color' => $color, 'created_by' => $context->sub, 'created_at' => now(), 'updated_at' => now()]);
                $this->audit->record('label.created', $context->workspaceId, 'label', $existing[$key], null, ['name' => $name, 'color' => $color], $context->sub);
            }
            $this->db->table('task_labels')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'label_id' => $existing[$key], 'created_at' => now()]);
        }

        return $skipped;
    }

    /**
     * The rows of one value on the target's field; null: it cannot be said there (left out).
     *
     * @param  array{name: string, type: string, text: string|null, number: float|null, date: string|null, bool: bool|null, subs: list<string>, options: list<string>}  $value
     * @param  callable(string): bool  $personAllowed
     * @return list<array<string, mixed>>|null
     */
    private function rows(string $fieldId, array $value, callable $personAllowed): ?array
    {
        if (in_array($value['type'], ['select', 'multi_select'], true)) {
            $options = $this->db->table('custom_field_options')->where('field_id', $fieldId)->whereNull('deleted_at')->pluck('id', 'name')
                ->mapWithKeys(fn ($id, $name): array => [mb_strtolower((string) $name) => (string) $id])->all();
            $rows = [];
            foreach ($value['options'] as $option) {
                if (! isset($options[mb_strtolower($option)])) {
                    return null;
                }
                $rows[] = ['option_id' => $options[mb_strtolower($option)]];
            }

            return $rows === [] ? null : array_values(array_unique($rows, SORT_REGULAR));
        }
        if ($value['type'] === 'person') {
            foreach ($value['subs'] as $sub) {
                if (! $personAllowed($sub)) {
                    return null;
                }
            }

            return $value['subs'] === [] ? null : array_map(fn (string $sub): array => ['value_sub' => $sub], $value['subs']);
        }

        $row = match ($value['type']) {
            'number' => $value['number'] === null ? null : ['value_number' => $value['number']],
            'date' => $value['date'] === null ? null : ['value_date' => $value['date']],
            'checkbox' => $value['bool'] === null ? null : ['value_bool' => $value['bool']],
            default => $value['text'] === null ? null : ['value_text' => $value['text']],
        };

        return $row === null ? null : [$row];
    }
}
