<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class QuickAddRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:1000'],
            'literal' => ['sometimes', 'array', 'max:20'],
            'literal.*' => ['string', 'max:100'],
        ];
    }

    /** @return list<string> */
    public function literal(): array
    {
        return array_values(array_map('strval', (array) $this->validated('literal', [])));
    }
}
