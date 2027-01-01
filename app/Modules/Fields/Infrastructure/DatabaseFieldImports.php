<?php

declare(strict_types=1);

namespace App\Modules\Fields\Infrastructure;

use App\Modules\Fields\Application\Actions\ManageFields;
use App\Modules\Fields\Domain\Contracts\FieldImports;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseFieldImports implements FieldImports
{
    /** Imported labels take the palette's hues in turn (spec 4: labels are coloured). */
    private const COLORS = ['task', 'mail', 'support', 'pay', 'sign', 'sec'];

    public function __construct(private readonly ConnectionInterface $db) {}

    public function labels(WorkspaceContext $context, array $names): array
    {
        $map = [];
        $created = [];
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:labels:'.$context->workspaceId]);
        $existing = $this->db->table('labels')->whereNull('deleted_at')->get(['id', 'name'])
            ->mapWithKeys(fn (object $l): array => [mb_strtolower((string) $l->name) => (string) $l->id])->all();
        $count = count($existing);
        foreach ($names as $name) {
            $name = mb_substr(trim($name), 0, 64);
            $key = mb_strtolower($name);
            if ($name === '' || isset($map[$key])) {
                continue;
            }
            if (! isset($existing[$key])) {
                $existing[$key] = (string) Str::ulid();
                $this->db->table('labels')->insert(['id' => $existing[$key], 'workspace_id' => $context->workspaceId, 'name' => $name, 'color' => self::COLORS[$count++ % count(self::COLORS)], 'created_by' => $context->sub, 'created_at' => now(), 'updated_at' => now()]);
                $created[] = $existing[$key];
            }
            $map[$key] = $existing[$key];
        }

        return [$map, $created];
    }

    public function tag(WorkspaceContext $context, string $taskId, array $labelIds): void
    {
        foreach (array_unique($labelIds) as $labelId) {
            $this->db->table('task_labels')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'label_id' => $labelId, 'created_at' => now()]);
        }
    }

    public function field(WorkspaceContext $context, string $projectId, string $name, string $type, array $options, array $colors = []): ?array
    {
        $name = mb_substr(trim($name), 0, 80);
        $field = $this->db->table('custom_fields')->where('project_id', $projectId)->whereNull('deleted_at')->whereRaw('lower(name) = ?', [mb_strtolower($name)])->where('type', $type)->first(['id']);
        $created = false;
        if ($field === null) {
            $fields = $this->db->table('custom_fields')->where('project_id', $projectId)->whereNull('deleted_at');
            if ($fields->count() >= ManageFields::MAX_PER_PROJECT) {
                return null;
            }
            $id = (string) Str::ulid();
            $this->db->table('custom_fields')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'name' => $name, 'type' => $type,
                'position' => FractionalIndex::between($fields->max('position') === null ? null : (string) $fields->max('position'), null), 'created_by' => $context->sub,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $created = true;
        } else {
            $id = (string) $field->id;
        }

        $known = $this->db->table('custom_field_options')->where('field_id', $id)->whereNull('deleted_at')->orderBy('position')->get(['id', 'name', 'position']);
        $map = $known->mapWithKeys(fn (object $o): array => [(string) $o->name => (string) $o->id])->all();
        $last = $known->last()?->position;
        foreach (array_slice($options, 0, ManageFields::MAX_OPTIONS) as $option) {
            $option = mb_substr(trim($option), 0, 80);
            if ($option === '' || isset($map[$option]) || count($map) >= ManageFields::MAX_OPTIONS) {
                continue;
            }
            $last = FractionalIndex::between($last === null ? null : (string) $last, null);
            $map[$option] = (string) Str::ulid();
            $this->db->table('custom_field_options')->insert(['id' => $map[$option], 'workspace_id' => $context->workspaceId, 'field_id' => $id, 'name' => $option, 'color' => in_array($colors[$option] ?? null, self::COLORS, true) ? $colors[$option] : self::COLORS[count($map) % count(self::COLORS)], 'position' => $last, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['id' => $id, 'created' => $created, 'options' => $map];
    }

    public function value(WorkspaceContext $context, string $taskId, string $fieldId, string $type, string|array|null $value, array $options): void
    {
        $this->db->table('task_field_values')->where('task_id', $taskId)->where('field_id', $fieldId)->delete();
        $rows = match ($type) {
            'number' => is_string($value) && is_numeric(str_replace(',', '.', $value)) ? [['value_number' => (float) str_replace(',', '.', $value)]] : [],
            'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? [['value_date' => $value]] : [],
            'checkbox' => in_array(is_string($value) ? mb_strtolower($value) : null, ['1', 'true', 'yes', 'igen', 'x'], true) ? [['value_bool' => true]] : [],
            'select' => is_string($value) && isset($options[trim($value)]) ? [['option_id' => $options[trim($value)]]] : [],
            'multi_select' => array_values(array_map(fn (string $o): array => ['option_id' => $options[$o]], array_filter((array) $value, fn ($o): bool => is_string($o) && isset($options[$o])))),
            'person' => array_values(array_map(fn (string $sub): array => ['value_sub' => $sub], array_slice(array_filter((array) $value, 'is_string'), 0, 1))),
            default => is_string($value) && trim($value) !== '' ? [['value_text' => mb_substr($value, 0, 2000)]] : [],
        };
        foreach ($rows as $row) {
            $this->db->table('task_field_values')->insert([...$row, 'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'field_id' => $fieldId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function remove(WorkspaceContext $context, array $labelIds, array $fieldIds): void
    {
        if ($labelIds !== []) {
            $this->db->table('task_labels')->whereIn('label_id', $labelIds)->delete();
            $this->db->table('labels')->whereIn('id', $labelIds)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        }
        if ($fieldIds !== []) {
            $this->db->table('custom_fields')->whereIn('id', $fieldIds)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        }
    }
}
