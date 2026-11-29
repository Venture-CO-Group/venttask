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
            'sort.field' => ['required_with:sort', 'string', 'regex:/^(position|due|priority|title|created|field:[0-9A-HJKMNP-TV-Z]{26})$/'],
            'sort.dir' => ['required_with:sort', Rule::in(['asc', 'desc'])],
            'group' => ['sometimes', Rule::in(['section', 'assignee', 'priority', 'due'])],
            'collapsed' => ['sometimes', 'array', 'max:50'],
            'collapsed.*' => ['string', $ulid],
            'board_scroll' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            // M6.2 T7: show covers on board cards. The card-appearance panel (M6.3 N2) owns this key
            // and adds its other switches beside it.
            'card' => ['sometimes', 'array:cover'],
            'card.cover' => ['sometimes', 'boolean'],
        ];
    }
}
