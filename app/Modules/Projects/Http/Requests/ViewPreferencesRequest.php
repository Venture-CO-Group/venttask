<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A closed shape: nothing else is stored in a person's view preferences. The limits keep the largest
 * valid document under the table's 4 KB check (20 × 67 + 10 × 29 + 5 × 96 + 50 × 29 + the rest ≈ 3.7 KB), so a valid
 * request never ends in a database error.
 */
final class ViewPreferencesRequest extends FormRequest
{
    /** The card-appearance switches (M6.3 N2); custom fields are a list beside them. */
    public const CARD_SWITCHES = ['cover', 'assignee', 'due', 'priority', 'labels', 'subtasks', 'files'];

    /** What the list, board and calendar sort by (`sort`). */
    public const SORT_FIELD = '/^(position|due|priority|title|created|field:[0-9A-HJKMNP-TV-Z]{26})$/';

    /** M7.4: what the Table sorts by (`table_sort`) — its own levels, so the list never meets a field it cannot sort. */
    public const TABLE_SORT_FIELD = '/^(due|start|priority|title|created|section|assignee|completed|estimate|logged|field:[0-9A-HJKMNP-TV-Z]{26})$/';

    /** M7.4 (dev note 1): a Table column — a built-in field or a project's custom field. */
    public const COLUMN = '/^(title|assignees|due|start|section|priority|labels|completed|estimate|logged|field:[0-9A-HJKMNP-TV-Z]{26})$/';

    public const MAX_COLUMNS = 60;

    public const MIN_WIDTH = 48;

    public const MAX_WIDTH = 640;

    /**
     * M7.4 (dev notes 1, 4): the Table's rules — visible columns in order, widths per column, and its
     * own sort levels (three at most; the list's `sort` stays the list's). Shared with a table saved view.
     *
     * @return array<string, mixed>
     */
    public static function tableRules(string $prefix = ''): array
    {
        return [
            "{$prefix}columns" => ['sometimes', 'list', 'max:'.self::MAX_COLUMNS],
            "{$prefix}columns.*" => ['string', 'distinct', 'regex:'.self::COLUMN],
            "{$prefix}widths" => ['sometimes', 'array', 'max:'.self::MAX_COLUMNS, function (string $attribute, mixed $value, \Closure $fail): void {
                foreach (array_keys(is_array($value) ? $value : []) as $key) {
                    if (preg_match(self::COLUMN, (string) $key) !== 1) {
                        $fail('errors.validation_failed');
                    }
                }
            }],
            "{$prefix}widths.*" => ['integer', 'min:'.self::MIN_WIDTH, 'max:'.self::MAX_WIDTH],
            "{$prefix}table_sort" => ['sometimes', 'list', 'max:3'],
            "{$prefix}table_sort.*" => ['array:field,dir'],
            "{$prefix}table_sort.*.field" => ['required', 'string', 'distinct', 'regex:'.self::TABLE_SORT_FIELD],
            "{$prefix}table_sort.*.dir" => ['required', Rule::in(['asc', 'desc'])],
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

        return [
            'filter' => ['sometimes', 'array:mine,week,overdue,assignees,labels,fields,status'],
            // custom field id → the option, person or "1" a task must have (M3.4)
            'filter.fields' => ['sometimes', 'array', 'max:5', function (string $attribute, mixed $value, \Closure $fail): void {
                foreach (array_keys(is_array($value) ? $value : []) as $key) {
                    if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', (string) $key) !== 1) {
                        $fail('errors.validation_failed');
                    }
                }
            }],
            'filter.fields.*' => ['string', 'max:64'],
            'filter.labels' => ['sometimes', 'array', 'max:10'],
            'filter.labels.*' => ['string', $ulid],
            'filter.mine' => ['sometimes', 'boolean'],
            'filter.week' => ['sometimes', 'boolean'],
            'filter.overdue' => ['sometimes', 'boolean'],
            'filter.assignees' => ['sometimes', 'array', 'max:20'],
            'filter.assignees.*' => ['string', 'max:64'],
            'filter.status' => ['sometimes', Rule::in(['open', 'done', 'all'])],
            'sort' => ['sometimes', 'array:field,dir'],
            'sort.field' => ['required_with:sort', 'string', 'regex:'.self::SORT_FIELD],
            'sort.dir' => ['required_with:sort', Rule::in(['asc', 'desc'])],
            'group' => ['sometimes', Rule::in(['section', 'assignee', 'priority', 'due'])],
            'collapsed' => ['sometimes', 'array', 'max:50'],
            'collapsed.*' => ['string', $ulid],
            'board_scroll' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            // M6.3 N2 (Figma 139:19947): what board cards show — a person's override of the project's
            // default. `cover` came first (M6.2 T7). At most four custom fields.
            'card' => ['sometimes', 'nullable', 'array:'.implode(',', self::CARD_SWITCHES).',fields'],
            ...array_combine(array_map(fn (string $k): string => "card.{$k}", self::CARD_SWITCHES), array_fill(0, count(self::CARD_SWITCHES), ['sometimes', 'boolean'])),
            'card.fields' => ['sometimes', 'array', 'max:4'],
            'card.fields.*' => ['string', $ulid, 'distinct'],
            // M6.3 N1 (Figma 140:20912): board swimlanes and the collapsed lanes (a person's id, a
            // priority, a label or an option id). `lanes` and `card` are kept in their own column
            // (view_preferences.board, 2 KB): 20 × 68 + the card ≈ 1.7 KB.
            'lanes' => ['sometimes', 'array:by,field,collapsed'],
            'lanes.by' => ['required_with:lanes', Rule::in(['none', 'assignee', 'priority', 'label', 'field'])],
            'lanes.field' => ['required_if:lanes.by,field', 'nullable', 'string', $ulid],
            'lanes.collapsed' => ['sometimes', 'array', 'max:20'],
            'lanes.collapsed.*' => ['string', 'max:64'],
            ...self::tableRules(),
            // M7.5 (Figma 167:26618 dev note 4): the Timeline's zoom.
            'zoom' => ['sometimes', Rule::in(['day', 'week', 'month'])],
            // Its own grouping, so the list's (priority, due) is never overwritten by the Timeline's.
            'timeline_group' => ['sometimes', Rule::in(['section', 'assignee'])],
        ];
    }
}
