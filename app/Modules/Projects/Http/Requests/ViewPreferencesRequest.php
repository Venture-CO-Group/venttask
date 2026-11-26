<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A closed shape: nothing else is stored in a person's view preferences. The limits keep the largest
 * valid document under the table's 4 KB check (20 × 64 + 50 × 26 + the rest ≈ 2.8 KB), so a valid
 * request never ends in a database error.
 */
final class ViewPreferencesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

        return [
            'filter' => ['sometimes', 'array:mine,week,overdue,assignees,status'],
            'filter.mine' => ['sometimes', 'boolean'],
            'filter.week' => ['sometimes', 'boolean'],
            'filter.overdue' => ['sometimes', 'boolean'],
            'filter.assignees' => ['sometimes', 'array', 'max:20'],
            'filter.assignees.*' => ['string', 'max:64'],
            'filter.status' => ['sometimes', Rule::in(['open', 'done', 'all'])],
            'sort' => ['sometimes', 'array:field,dir'],
            'sort.field' => ['required_with:sort', Rule::in(['position', 'due', 'priority', 'title', 'created'])],
            'sort.dir' => ['required_with:sort', Rule::in(['asc', 'desc'])],
            'group' => ['sometimes', Rule::in(['section', 'assignee', 'priority', 'due'])],
            'collapsed' => ['sometimes', 'array', 'max:50'],
            'collapsed.*' => ['string', $ulid],
            'board_scroll' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
