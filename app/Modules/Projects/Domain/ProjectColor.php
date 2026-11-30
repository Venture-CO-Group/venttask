<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use Illuminate\Validation\Rule;

/**
 * M6.10 (Figma 152:25740, dev note 2): a project's colour is one of the ten app identity tokens the
 * icon & colour picker offers (`--vt-app-<name>` from @venture/design) — never a free colour. Colours
 * stored before (another app hue, a template's) are still shown; a write takes only these.
 */
final class ProjectColor
{
    public const TOKENS = ['task', 'pay', 'sso', 'mail', 'sec', 'docs', 'post', 'studio', 'url', 'support'];

    /** @return list<mixed> the validation rules of an optional colour field */
    public static function rules(): array
    {
        return ['sometimes', 'nullable', 'string', Rule::in(self::TOKENS)];
    }
}
