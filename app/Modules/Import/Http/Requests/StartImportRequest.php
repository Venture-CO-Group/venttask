<?php

declare(strict_types=1);

namespace App\Modules\Import\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StartImportRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'bytes' => ['required', 'integer', 'min:1'],
        ];
    }
}
