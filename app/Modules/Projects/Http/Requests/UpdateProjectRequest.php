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
        ];
    }
}
