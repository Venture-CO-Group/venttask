<?php

declare(strict_types=1);

namespace App\Modules\Localization\Domain;

enum SupportedLocale: string
{
    case English = 'en';
    case Hungarian = 'hu';
    case German = 'de';
    case Russian = 'ru';
    case Spanish = 'es';

    public static function fromBrowser(?string $acceptLanguage): self
    {
        foreach (explode(',', (string) $acceptLanguage) as $part) {
            $code = strtolower(substr(trim($part), 0, 2));
            $locale = self::tryFrom($code);
            if ($locale !== null) {
                return $locale;
            }
        }

        return self::English;
    }

    public function nativeName(): string
    {
        return match ($this) {
            self::English => 'English',
            self::Hungarian => 'Magyar',
            self::German => 'Deutsch',
            self::Russian => 'Русский',
            self::Spanish => 'Español',
        };
    }
}
