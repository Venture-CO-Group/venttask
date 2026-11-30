<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;
use App\Modules\Platform\Infrastructure\CryptoCoreSecretSealer;
use Tests\TestCase;

uses(TestCase::class);

/*
 * ADR-0010 for every stored secret (M6.8: the Google refresh token) on the real @venture/crypto-core:
 * the envelope is the Asana import's (its v1 KAT opens here), bound to its row through the aad.
 */
function platformSealer(?string $kek = null): CryptoCoreSecretSealer
{
    config(['venttask.crypto.library' => (string) getenv('CRYPTO_CORE_LIBRARY'), 'venttask.crypto.token_kek' => $kek ?? base64_encode(str_repeat("\x07", 32))]);

    return CryptoCoreSecretSealer::fromConfig();
}

it('opens the v1 envelope made by crypto-core v0.1.0 (the Asana KAT)', function () {
    $envelope = 'eyJ2IjoxLCJkZWsiOiJvbXJjWVhuNm92XC9TWks2b1dtdkVSQTNcL25pOUp0U3lxR0hhTk45YjhmMkpnQUIzNU10bHJ4WHZ0XC9uWGRjdWpzYXk1anJybTJPRURtZXp3a1hqQ2QrbCtxaVlIVDdsbHEiLCJjdCI6IlJKT1hEbGpmMkV6cDMyb3BadHUrUlV5Nk9sVjBsSXZUSkRBMEQ3cGl2YXBIbXk4T3hWaXNpNmY2XC9tOW5manBGVHlSalRTTUxsS0lCZnk3MXEyV3VcL1E9PSJ9';
    expect(platformSealer()->open($envelope, 'venttask:import:kat:v1')->reveal())->toBe('2/kat/known-answer-token');
});

it('binds a sealed refresh token to its row and key', function () {
    $sealer = platformSealer();
    $sealed = $sealer->seal(new Secret('1//refresh-token'), 'venttask:oauth:google:sub-a:01A');
    expect($sealed)->not->toContain('refresh')
        ->and($sealer->open($sealed, 'venttask:oauth:google:sub-a:01A')->reveal())->toBe('1//refresh-token');
    expect(fn () => $sealer->open($sealed, 'venttask:oauth:google:sub-b:01A'))->toThrow(SealRefused::class)
        ->and(fn () => platformSealer(base64_encode(str_repeat("\x08", 32)))->open($sealed, 'venttask:oauth:google:sub-a:01A'))->toThrow(SealRefused::class);
});

it('refuses without a 32-byte key, and never shows the secret', function () {
    expect(platformSealer('')->available())->toBeFalse();
    expect(fn () => platformSealer('')->seal(new Secret('x'), 'a'))->toThrow(SealRefused::class);
    $secret = new Secret('1//refresh-token');
    expect(print_r($secret, true))->not->toContain('refresh')->and(json_encode([$secret]))->not->toContain('refresh')
        ->and((string) $secret)->toBe('[secret]')->and(fn () => serialize($secret))->toThrow(LogicException::class);
});
