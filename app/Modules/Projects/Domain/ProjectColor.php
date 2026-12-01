<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

/**
 * M6.10 (Figma 152:25740, dev note 2): a project's colour is one of the ten app identity tokens the
 * icon & colour picker offers (`--vt-app-<name>` from @venture/design) — never a free colour. Colours
 * stored before (another app hue, a template's) are still shown.
 *
 * Closing review I3: /v1 is never narrowed — a write still takes the earlier shape (`[a-z0-9-]`, up
 * to 32 characters) and stores the nearest of the ten tokens. The mapping (nearest hue of the
 *
 * @venture/design app palette): hub → post, engh → sso, vault → pay, pass → pay, sign → studio,
 * cookie → support, os → docs, current → task; anything else → task (the default).
 */
final class ProjectColor
{
    public const TOKENS = ['task', 'pay', 'sso', 'mail', 'sec', 'docs', 'post', 'studio', 'url', 'support'];

    public const DEFAULT = 'task';

    /** The other @venture/design app hues → the nearest of the ten tokens. */
    public const NEAREST = [
        'hub' => 'post', 'engh' => 'sso', 'vault' => 'pay', 'pass' => 'pay', 'sign' => 'studio',
        'cookie' => 'support', 'os' => 'docs', 'current' => 'task',
    ];

    /** @return list<mixed> the validation rules of an optional colour field (the /v1 shape, unchanged) */
    public static function rules(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'];
    }

    /** One of the ten tokens for a validated colour; null stays null (no colour). */
    public static function normalise(?string $color): ?string
    {
        if ($color === null) {
            return null;
        }
        if (in_array($color, self::TOKENS, true)) {
            return $color;
        }

        return self::NEAREST[$color] ?? self::DEFAULT;
    }
}
