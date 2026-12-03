<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M7.3 (Figma 167:26610 dev notes 1–3): a saved view's shape. The config is closed: the view
 * settings a person's view_preferences hold (filter, sort, group, swimlanes, card fields — the same
 * limits), plus the table's columns (M7.4) and the timeline's zoom (M7.5). Collapsed groups, lanes
 * and the board's scroll stay personal (view_preferences), never in a view. The rules are read by
 * the controller after the visibility check, so an unseen project or view is 404 before any 422.
 */
final class SavedViewRequest extends FormRequest
{
    /** What the API accepts now (M7.4 table, M7.5 timeline). */
    public const TYPES = ['list', 'board', 'calendar', 'table', 'timeline'];

    public const CONFIG_KEYS = ['filter', 'sort', 'group', 'lanes', 'card', 'columns', 'widths', 'table_sort', 'zoom', 'timeline_group'];

    /** M7.4: the Table's own settings — only a table view carries them (another type would hold them unseen). */
    public const TABLE_ONLY = ['columns', 'widths', 'table_sort'];

    /** M7.5: the Timeline's own settings — only a timeline view carries them. */
    public const TIMELINE_KEYS = ['zoom', 'timeline_group'];

    /** The table's CHECK (octet_length(config::text) <= 16384), with room for jsonb's own spacing. */
    public const CONFIG_BYTES = 12000;

    /** @return array<string, mixed> */
    public static function creating(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                $length = mb_strlen(trim((string) $value));
                if ($length < 1 || $length > 60) {
                    $fail('errors.validation_failed');
                }
            }],
            'view_type' => ['required', Rule::in(self::TYPES)],
            'shared' => ['sometimes', 'boolean'],
            ...self::config(required: true, currentType: null),
        ];
    }

    /**
     * `$currentType`: the view's type now — a table view keeps its table settings unless the same
     * write turns it into another type.
     *
     * @return array<string, mixed>
     */
    public static function updating(?string $currentType = null): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';
        $rules = self::creating();

        return [
            'name' => ['sometimes', ...array_slice($rules['name'], 1)],
            'view_type' => ['sometimes', Rule::in(self::TYPES)],
            ...self::config(required: false, currentType: $currentType),
            'after_id' => ['sometimes', 'nullable', 'string', $ulid],
            'before_id' => ['sometimes', 'nullable', 'string', $ulid],
        ];
    }

    /** @return array<string, mixed> */
    private static function config(bool $required, ?string $currentType): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';
        $out = [
            // An empty object arrives as []; `present` keeps it valid ("the defaults").
            'config' => [$required ? 'present' : 'sometimes', 'array:'.implode(',', self::CONFIG_KEYS)],
        ];
        foreach ((new ViewPreferencesRequest)->rules() as $key => $rule) {
            $root = explode('.', $key)[0];
            if (in_array($root, ['filter', 'sort', 'group', 'card', 'lanes'], true) && ! str_starts_with($key, 'lanes.collapsed')) {
                $out["config.{$key}"] = $key === 'lanes' ? ['sometimes', 'array:by,field'] : $rule;
            }
        }
        $out['config.lanes.by'] = ['required_with:config.lanes', Rule::in(['none', 'assignee', 'priority', 'label', 'field'])];
        $out['config.lanes.field'] = ['required_if:config.lanes.by,field', 'nullable', 'string', $ulid];
        $out['config.sort.field'] = ['required_with:config.sort', 'string', 'regex:'.ViewPreferencesRequest::SORT_FIELD];
        $out['config.sort.dir'] = ['required_with:config.sort', Rule::in(['asc', 'desc'])];
        // M7.4 (dev notes 1, 4): the table's visible columns in order, their widths and its own sort
        // levels — the same rules as a person's view_preferences. Review (M7.3): only a table view
        // carries them; another type would hold them unseen (always "Modified", dropped on Update).
        $table = ViewPreferencesRequest::tableRules('config.');
        $onlyTable = $currentType === 'table'
            ? 'prohibited_if:view_type,'.implode(',', array_diff(self::TYPES, ['table']))
            : 'prohibited_unless:view_type,table';
        foreach (self::TABLE_ONLY as $key) {
            $table["config.{$key}"] = ['sometimes', $onlyTable, ...array_slice($table["config.{$key}"], 1)];
        }
        $out = [...$out, ...$table];
        // M7.5: the timeline's zoom and grouping — the same rule for a timeline view.
        $onlyTimeline = $currentType === 'timeline'
            ? 'prohibited_if:view_type,'.implode(',', array_diff(self::TYPES, ['timeline']))
            : 'prohibited_unless:view_type,timeline';
        $out['config.zoom'] = ['sometimes', $onlyTimeline, Rule::in(['day', 'week', 'month'])];
        $out['config.timeline_group'] = ['sometimes', $onlyTimeline, Rule::in(['section', 'assignee'])];
        // Security review: a list is a list (a keyed object would slip its keys past the item rules and
        // past the erasure's scrub), and the whole config fits the table's 16 KB check (422, not 500).
        foreach (['filter.assignees', 'filter.labels', 'card.fields'] as $list) {
            $out["config.{$list}"] = ['sometimes', 'list', $list === 'card.fields' ? 'max:4' : ($list === 'filter.labels' ? 'max:10' : 'max:20')];
        }
        $out['config'][] = function (string $attribute, mixed $value, \Closure $fail): void {
            if (strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE)) > self::CONFIG_BYTES) {
                $fail('errors.validation_failed');
            }
        };

        return $out;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::creating();
    }
}
