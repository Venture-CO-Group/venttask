<?php

declare(strict_types=1);

namespace App\Modules\Localization\Application\Queries;

use App\Modules\Localization\Domain\SupportedLocale;
use RuntimeException;

/**
 * The same message catalogue the UI uses (lang/{locale}/app.json), for the few texts the server
 * writes as user content — e.g. the section names and sample tasks of a project template, which
 * become the user's own data in the creator's language. Plain messages only (no ICU arguments).
 */
final class Messages
{
    /** @var array<string, array<string, string>> */
    private array $catalogues = [];

    public function text(string $locale, string $key): string
    {
        $locale = (SupportedLocale::tryFrom($locale) ?? SupportedLocale::English)->value;
        $catalogue = $this->catalogue($locale);
        $text = $catalogue[$key] ?? $this->catalogue(SupportedLocale::English->value)[$key] ?? null;
        if ($text === null) {
            throw new RuntimeException("Missing message key: {$key}");
        }

        return $text;
    }

    /** @return array<string, string> */
    private function catalogue(string $locale): array
    {
        if (! isset($this->catalogues[$locale])) {
            $data = json_decode((string) file_get_contents(lang_path("{$locale}/app.json")), true, 32, JSON_THROW_ON_ERROR);
            $this->catalogues[$locale] = self::flatten(is_array($data) ? $data : []);
        }

        return $this->catalogues[$locale];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, string>
     */
    private static function flatten(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            if (is_array($value)) {
                $out += self::flatten($value, $path);
            } elseif (is_scalar($value)) {
                $out[$path] = (string) $value;
            }
        }

        return $out;
    }
}
