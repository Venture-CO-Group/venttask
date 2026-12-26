<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Support;

/**
 * The design system's VtIcon glyphs for server-rendered pages (the public form and board): path data
 * from @venture-co-group/ui, copied by scripts/server-icons.mjs into resources/data/vt-icons.json.
 */
final class Icons
{
    /** @var array{stroke: float, icons: array<string, list<string>>}|null */
    private static ?array $data = null;

    public static function svg(string $name, int $size = 16, string $class = ''): string
    {
        self::$data ??= json_decode((string) file_get_contents(resource_path('data/vt-icons.json')), true, 8, JSON_THROW_ON_ERROR);
        $paths = self::$data['icons'][$name] ?? [];
        $d = implode('', array_map(fn (string $p): string => '<path d="'.e($p).'"/>', $paths));

        return sprintf(
            '<svg class="vt-icon %s" width="%d" height="%d" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="%s" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%s</svg>',
            e($class), $size, $size, e((string) self::$data['stroke']), $d,
        );
    }
}
