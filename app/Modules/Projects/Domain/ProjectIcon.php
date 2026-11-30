<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

/**
 * M6.1 U6 (spec 23.1): a project's icon is a Venture glyph name (`layout`, `rocket` …) or exactly
 * one emoji (with skin tone, flag or ZWJ sequence) — never text or markup. Replaces the colour dot
 * in the sidebar; the colour stays.
 */
final class ProjectIcon
{
    private const GLYPH = '/^[a-z0-9-]{1,32}$/';

    private const EMOJI = '/^(?:\p{Extended_Pictographic}|\p{Regional_Indicator}{2}|[0-9#*]\x{FE0F}?\x{20E3})(?:\x{FE0F}|\p{Emoji_Modifier}|\x{200D}\p{Extended_Pictographic}\x{FE0F}?)*$/u';

    public static function isValid(string $icon): bool
    {
        if (preg_match(self::GLYPH, $icon) === 1) {
            return true;
        }

        return mb_strlen($icon) <= 32
            && preg_match(self::EMOJI, $icon) === 1
            && (! function_exists('grapheme_strlen') || grapheme_strlen($icon) === 1);
    }

    /** @return list<mixed> the validation rules of an optional icon field */
    public static function rules(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || ! self::isValid($value)) {
                $fail(__('validation.regex', ['attribute' => $attribute]));
            }
        }];
    }
}
