<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Domain\ProjectColor;
use App\Modules\Projects\Domain\ProjectIcon;
use App\Modules\Projects\Domain\ProjectTemplates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreProjectRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'visibility' => ['sometimes', Rule::in(['workspace', 'private'])],
            'default_view' => ['sometimes', Rule::in(['list', 'board', 'calendar'])],
            'color' => ProjectColor::rules(),
            'icon' => ProjectIcon::rules(),
            'template' => ['sometimes', 'nullable', Rule::in(ProjectTemplates::keys())],
            // spec 12 step 3: three sample tasks that teach ticking off, dragging and quick add.
            'tutorial' => ['sometimes', 'boolean'],
        ];
    }
}
