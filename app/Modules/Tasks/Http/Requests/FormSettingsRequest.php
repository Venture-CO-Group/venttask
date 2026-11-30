<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

/**
 * M6.6 E3: the shapes of a form's create and save. The questions themselves are checked one by one
 * against the project's fields in FormQuestions (422 keyed by question).
 */
final class FormSettingsRequest
{
    private const ULID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /** @return array<string, list<mixed>> */
    public static function create(): array
    {
        return ['name' => ['required', 'string', 'min:1', 'max:120']];
    }

    /** @return array<string, list<mixed>> */
    public static function update(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'intro' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'questions' => ['sometimes', 'array', 'list', 'min:1', 'max:20'],
            'section_id' => ['sometimes', 'nullable', 'string', self::ULID],
            'assignee_sub' => ['sometimes', 'nullable', 'string', 'max:255'],
            'allow_files' => ['sometimes', 'boolean'],
            'notify_followers' => ['sometimes', 'boolean'],
            'send_receipt' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }
}
