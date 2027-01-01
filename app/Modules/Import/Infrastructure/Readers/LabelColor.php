<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

/** A source's label colour as the closest of the option colours we have (by hue) — no colour of its own is stored. */
final class LabelColor
{
    /** Option colour → its hue (--vt-app-*). */
    private const HUES = ['sec' => 354, 'support' => 27, 'task' => 50, 'pay' => 160, 'mail' => 200, 'sign' => 292];

    public static function nearest(?string $hex): ?string
    {
        if ($hex === null || preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m) !== 1) {
            return null;
        }
        [$r, $g, $b] = [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
        $max = max($r, $g, $b);
        $range = $max - min($r, $g, $b);
        if ($range < 40) {
            return null; // a grey is none of them
        }
        $hue = 60 * match (true) {
            $max === $r => fmod(($g - $b) / $range + 6, 6),
            $max === $g => ($b - $r) / $range + 2,
            default => ($r - $g) / $range + 4,
        };
        $away = array_map(fn (int $h): float => min(abs($h - $hue), 360 - abs($h - $hue)), self::HUES);

        return (string) array_search(min($away), $away, true);
    }
}
