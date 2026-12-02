<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** M7.9 (Figma 167:26634 "Show on the public board"): what the public board shows besides titles. */
final class PublicBoardOptionsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'show_assignees' => ['sometimes', 'boolean'],
            'show_due' => ['sometimes', 'boolean'],
            'show_labels' => ['sometimes', 'boolean'],
        ];
    }
}
