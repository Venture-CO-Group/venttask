<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Domain\ProjectIcon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateProjectRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'visibility' => ['sometimes', Rule::in(['workspace', 'private'])],
            'default_view' => ['sometimes', Rule::in(['list', 'board', 'calendar'])],
            'member_default_role' => ['sometimes', Rule::in(['editor', 'commenter', 'viewer'])],
            'color' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
            'icon' => ProjectIcon::rules(),
            'archived' => ['sometimes', 'boolean'],
            // M6.1 N4: owners and admins only (UpdateProject); a folder of this workspace (checked there).
            'folder_id' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
            // M6.3 N2: the card appearance everyone starts from (null: the built-in default).
            'card_defaults' => ['sometimes', 'nullable', 'array:'.implode(',', ViewPreferencesRequest::CARD_SWITCHES).',fields'],
            ...array_combine(array_map(fn (string $k): string => "card_defaults.{$k}", ViewPreferencesRequest::CARD_SWITCHES), array_fill(0, count(ViewPreferencesRequest::CARD_SWITCHES), ['sometimes', 'boolean'])),
            'card_defaults.fields' => ['sometimes', 'array', 'max:4'],
            'card_defaults.fields.*' => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/', 'distinct'],
            // M6.3 N6: the weekly "post a status update" reminder to the project's admins.
            'status_reminders' => ['sometimes', 'boolean'],
        ];
    }
}
