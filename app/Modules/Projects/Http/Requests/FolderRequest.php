<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Application\Actions\ManageFolders;
use Illuminate\Foundation\Http\FormRequest;

/** A folder's name: 1–80 characters, trimmed (/v1; the dialog limits to the Figma's 60); unique per workspace in ManageFolders. */
final class FolderRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:1', 'max:'.ManageFolders::NAME_MAX]];
    }
}
