<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CreateWorkspaceRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:80'],
            // spec 12 / Figma 119:8896: the workspace's language (its e-mails, its templates); mine if not chosen.
            'locale' => ['sometimes', 'nullable', 'string', 'in:en,hu,de,ru,es'],
        ];
    }
}
