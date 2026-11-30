<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Application\Actions\SaveTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M6.5 T6: saving, renaming and applying templates. The shapes are static: the controllers check
 * that the project or task exists for the person before anything is validated (an invisible one
 * never answers 422 — rule 2, the 404 walkers).
 */
final class TemplateRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::update();
    }

    /** @return array<string, mixed> */
    public static function save(bool $project): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'scope' => ['required', Rule::in(['workspace', 'personal'])],
            ...($project ? [
                'include' => ['sometimes', 'array:'.implode(',', SaveTemplate::INCLUDE)],
                'include.*' => ['boolean'],
            ] : []),
        ];
    }

    /** @return array<string, mixed> */
    public static function update(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    public static function newProject(): array
    {
        return [
            'template' => ['required', 'string', 'max:40', 'regex:/^([0-9A-HJKMNP-TV-Z]{26}|starter:[a-z]{1,20})$/'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'start_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'visibility' => ['sometimes', Rule::in(['workspace', 'private'])],
        ];
    }

    /** @return array<string, mixed> */
    public static function apply(): array
    {
        return [
            'template_id' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
            'section_id' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
        ];
    }
}
