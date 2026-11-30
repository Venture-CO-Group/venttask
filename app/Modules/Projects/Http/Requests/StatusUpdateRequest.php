<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Domain\ProjectStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M6.3 N6: a status and its Tiptap text (the allowlist is checked by the action). */
final class StatusUpdateRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::shape($this->isMethod('POST'));
    }

    /** @return array<string, mixed> */
    public static function shape(bool $creating): array
    {
        return [
            'status' => [$creating ? 'required' : 'sometimes', Rule::in(ProjectStatus::ALL)],
            'body' => [$creating ? 'required' : 'sometimes', 'array'],
            'body.type' => ['required_with:body', 'in:doc'],
        ];
    }
}
