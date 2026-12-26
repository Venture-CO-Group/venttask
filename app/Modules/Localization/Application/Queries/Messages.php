<?php

declare(strict_types=1);

namespace App\Modules\Localization\Application\Queries;

use App\Modules\Localization\Domain\SupportedLocale;
use MessageFormatter;
use RuntimeException;

/**
 * The same message catalogue the UI uses (lang/{locale}/app.json), for the few texts the server
 * writes as user content — e.g. the section names and sample tasks of a project template, which
 * become the user's own data in the creator's language, and e-mails in the recipient's language
 * (format(): ICU arguments and plurals, the same rules as the UI).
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

    /** @param  array<string, scalar|null>  $values  ICU arguments ({name}, {count, plural, …}) */
    public function format(string $locale, string $key, array $values = []): string
    {
        $locale = (SupportedLocale::tryFrom($locale) ?? SupportedLocale::English)->value;
        $formatter = new MessageFormatter($locale, $this->text($locale, $key));
        $text = $formatter->format(array_map(fn ($v) => $v ?? '', $values));
        if ($text === false) {
            throw new RuntimeException("Cannot format message {$key}: ".$formatter->getErrorMessage());
        }

        return $text;
    }

    /** @return array<string, string> */
    private function catalogue(string $locale): array
    {
        if (! isset($this->catalogues[$locale])) {
            // app.json is the UI's (keys as they are); every other file is a namespace (publicform.json → publicform.*).
            $catalogue = [];
            foreach (glob(lang_path("{$locale}/*.json")) ?: [] as $file) {
                $data = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
                $namespace = basename($file, '.json');
                $flat = self::flatten(is_array($data) ? $data : []);
                foreach ($flat as $key => $value) {
                    $catalogue[$namespace === 'app' ? $key : "{$namespace}.{$key}"] = $value;
                }
            }
            $this->catalogues[$locale] = $catalogue;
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
