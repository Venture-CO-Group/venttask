<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Application\Actions\ManageFolders;
use Illuminate\Foundation\Http\FormRequest;

/** A folder's name: 1–60 characters, trimmed (Figma 152:25876 dev note 3); unique per workspace in ManageFolders. */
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
