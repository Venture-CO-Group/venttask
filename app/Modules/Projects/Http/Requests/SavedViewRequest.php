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
    /** What the API accepts now; table and timeline come with their views (the schema allows them). */
    public const TYPES = ['list', 'board', 'calendar'];

    public const CONFIG_KEYS = ['filter', 'sort', 'group', 'lanes', 'card', 'columns', 'zoom'];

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
            ...self::config(required: true),
        ];
    }

    /** @return array<string, mixed> */
    public static function updating(): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';
        $rules = self::creating();

        return [
            'name' => ['sometimes', ...array_slice($rules['name'], 1)],
            'view_type' => ['sometimes', Rule::in(self::TYPES)],
            ...self::config(required: false),
            'after_id' => ['sometimes', 'nullable', 'string', $ulid],
            'before_id' => ['sometimes', 'nullable', 'string', $ulid],
        ];
    }

    /** @return array<string, mixed> */
    private static function config(bool $required): array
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
        $out['config.sort.field'] = ['required_with:config.sort', 'string', 'regex:/^(position|due|priority|title|created|field:[0-9A-HJKMNP-TV-Z]{26})$/'];
        $out['config.sort.dir'] = ['required_with:config.sort', Rule::in(['asc', 'desc'])];
        // M7.4 / M7.5: the table's visible columns (a built-in key or a custom field) and the timeline's zoom.
        $out['config.columns'] = ['sometimes', 'array', 'max:60'];
        $out['config.columns.*'] = ['string', 'distinct', 'regex:/^([a-z_]{1,32}|field:[0-9A-HJKMNP-TV-Z]{26})$/'];
        $out['config.zoom'] = ['sometimes', Rule::in(['day', 'week', 'month', 'quarter'])];

        return $out;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::creating();
    }
}
