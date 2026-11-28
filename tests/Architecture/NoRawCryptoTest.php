<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * Platform rule (crypto primitives only from @venture/crypto-core; ADR-0015 superseded, M5.6 B2):
 * no raw libsodium or OpenSSL primitive anywhere in the application code.
 */
it('calls no raw libsodium or OpenSSL primitive', function () {
    $offenders = [];
    foreach ((new Finder)->files()->in(dirname(__DIR__, 2).'/app')->name('*.php') as $file) {
        if (preg_match_all('/\b(sodium_crypto_\w+|openssl_(encrypt|decrypt|sign|verify|seal|open|pkey_\w+))\s*\(/', $file->getContents(), $m) > 0) {
            $offenders[] = $file->getRelativePathname().': '.implode(', ', array_unique($m[1]));
        }
    }

    expect($offenders)->toBe([]);
});
