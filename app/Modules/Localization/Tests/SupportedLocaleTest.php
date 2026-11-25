<?php

declare(strict_types=1);

use App\Modules\Localization\Domain\SupportedLocale;

it('picks the first supported browser language, else English', function (string $header, SupportedLocale $expected) {
    expect(SupportedLocale::fromBrowser($header))->toBe($expected);
})->with([
    ['hu-HU,hu;q=0.9,en;q=0.8', SupportedLocale::Hungarian],
    ['fr-FR,de;q=0.7', SupportedLocale::German],
    ['ru', SupportedLocale::Russian],
    ['pt-BR,pt;q=0.9', SupportedLocale::English],
    ['', SupportedLocale::English],
]);

it('names every language in its own language', function () {
    expect(array_map(fn (SupportedLocale $l) => $l->nativeName(), SupportedLocale::cases()))
        ->toBe(['English', 'Magyar', 'Deutsch', 'Русский', 'Español']);
});
