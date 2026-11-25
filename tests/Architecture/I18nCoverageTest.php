<?php

declare(strict_types=1);

function venttask_flatten_keys(array $messages, string $prefix = ''): array
{
    $keys = [];
    foreach ($messages as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
        $keys = is_array($value) ? [...$keys, ...venttask_flatten_keys($value, $path)] : [...$keys, $path];
    }

    return $keys;
}

it('has every message key in all five languages', function () {
    $root = dirname(__DIR__, 2).'/lang';
    $locales = ['en', 'hu', 'de', 'ru', 'es'];
    $reference = [];

    foreach (glob($root.'/en/*.json') as $file) {
        $reference[basename($file)] = venttask_flatten_keys(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
    }

    expect($reference)->not->toBeEmpty();

    foreach ($locales as $locale) {
        foreach ($reference as $name => $keys) {
            $path = "{$root}/{$locale}/{$name}";
            expect(file_exists($path))->toBeTrue("Missing {$locale}/{$name}");
            $other = venttask_flatten_keys(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
            expect(array_values(array_diff($keys, $other)))->toBe([], "Missing keys in {$locale}/{$name}");
            expect(array_values(array_diff($other, $keys)))->toBe([], "Extra keys in {$locale}/{$name}");
        }
    }
});
