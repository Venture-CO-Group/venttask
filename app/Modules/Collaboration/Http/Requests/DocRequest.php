<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Http\Requests;

/**
 * M6.6 E2: the shapes of a page's create, save and move. The controller asks only after it knows
 * the page or project is visible (an unseen one is 404 whatever the body); the body itself goes to
 * the allowlist in the action (RichText → 422).
 */
final class DocRequest
{
    private const ULID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /** @return array<string, list<mixed>> */
    public static function create(): array
    {
        // M7.2 (b): "From template" — a built-in one ("starter:<key>") or a saved doc template's id.
        return ['title' => ['required', 'string', 'min:1', 'max:200'], 'parent_id' => ['nullable', 'string', self::ULID],
            'template' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^(starter:[a-z_]{1,32}|[0-9A-HJKMNP-TV-Z]{26})$/']];
    }

    /** @return array<string, list<mixed>> */
    public static function save(): array
    {
        return ['title' => ['sometimes', 'string', 'min:1', 'max:200'], 'body' => ['sometimes', 'array']];
    }

    /** @return array<string, list<mixed>> M6.10 (extra 8): the copy's title, in the person's language */
    public static function duplicate(): array
    {
        return ['title' => ['required', 'string', 'min:1', 'max:200']];
    }

    /** @return array<string, list<mixed>> */
    public static function move(): array
    {
        return ['parent_id' => ['present', 'nullable', 'string', self::ULID], 'position' => ['required', 'integer', 'min:0', 'max:10000']];
    }
}
