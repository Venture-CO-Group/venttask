<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;
use App\Modules\Platform\Infrastructure\CryptoCoreSecretSealer;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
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

/*
 * ADR-0019: the key ring. VENTTASK_TOKEN_KEK is "k0"; VENTTASK_TOKEN_KEKS adds kid:base64 pairs and
 * VENTTASK_TOKEN_KEK_ACTIVE (default k0) picks the one new secrets are sealed with.
 */
function ringSealer(?string $legacy, ?string $ring, ?string $active): CryptoCoreSecretSealer
{
    config([
        'venttask.crypto.library' => (string) getenv('CRYPTO_CORE_LIBRARY'),
        'venttask.crypto.token_kek' => $legacy,
        'venttask.crypto.token_keks' => $ring,
        'venttask.crypto.token_kek_active' => $active,
    ]);

    return CryptoCoreSecretSealer::fromConfig();
}

it('seals v2 with the active kid — k0 when only the legacy key is set', function () {
    $legacy = ringSealer(base64_encode(str_repeat("\x07", 32)), null, null);
    expect($legacy->available())->toBeTrue()->and($legacy->activeKeyId())->toBe('k0')->and($legacy->keyIds())->toBe(['k0']);
    $sealed = $legacy->seal(new Secret('1//refresh-token'), 'aad');
    $envelope = json_decode((string) base64_decode($sealed), true);
    expect(array_keys($envelope))->toBe(['v', 'kid', 'dek', 'ct'])
        ->and($envelope['v'])->toBe(2)
        ->and($legacy->keyIdOf($sealed))->toBe('k0')
        ->and($legacy->needsRewrap($sealed))->toBeFalse();

    $ring = ringSealer(base64_encode(str_repeat("\x07", 32)), 'k1:'.base64_encode(str_repeat("\x09", 32)), 'k1');
    expect($ring->keyIds())->toBe(['k0', 'k1'])->and($ring->activeKeyId())->toBe('k1')
        ->and($ring->needsRewrap($sealed))->toBeTrue()
        ->and($ring->keyIdOf($ring->seal(new Secret('x'), 'aad')))->toBe('k1')
        ->and($ring->open($sealed, 'aad')->reveal())->toBe('1//refresh-token')
        ->and($ring->keyIdOf('not an envelope'))->toBeNull()
        ->and($ring->needsRewrap('not an envelope'))->toBeTrue();
});

it('is not available when the ring is wrong: active kid missing, a malformed entry, a short key, two values for one kid', function () {
    $k = fn (string $byte): string => base64_encode(str_repeat($byte, 32));
    expect(ringSealer($k("\x07"), null, 'k1')->available())->toBeFalse()
        ->and(ringSealer(null, 'k1', 'k1')->available())->toBeFalse()
        ->and(ringSealer(null, 'K1:'.$k("\x09"), 'K1')->available())->toBeFalse()
        ->and(ringSealer(null, 'k1:'.base64_encode('short'), 'k1')->available())->toBeFalse()
        ->and(ringSealer($k("\x07"), 'k0:'.$k("\x08"), 'k0')->available())->toBeFalse()
        ->and(ringSealer(null, 'k1:'.$k("\x09").',k1:'.$k("\x08"), 'k1')->available())->toBeFalse()
        ->and(ringSealer($k("\x07"), 'k0:'.$k("\x07").', k1:'.$k("\x09"), 'k1')->available())->toBeTrue()
        ->and(ringSealer(null, 'k1:'.$k("\x09"), 'k1')->available())->toBeTrue()
        // security review S2: one key under two kids is a rotation in name only
        ->and(ringSealer($k("\x07"), 'k1:'.$k("\x07"), 'k1')->available())->toBeFalse()
        ->and(ringSealer(null, 'k1:'.$k("\x09").',k2:'.$k("\x09"), 'k2')->available())->toBeFalse();
    // security review S1: an all-digit kid stays a string kid
    expect(ringSealer($k("\x07"), '123:'.$k("\x09"), '123')->keyIds())->toBe(['k0', '123']);
    expect(fn () => ringSealer($k("\x07"), null, 'k1')->seal(new Secret('x'), 'aad'))->toThrow(SealRefused::class);
});

it('refuses a kid missing from the ring and logs the kid only, never the secret or a key', function () {
    $old = ringSealer(base64_encode(str_repeat("\x07", 32)), null, null);
    $sealed = $old->seal(new Secret('1//refresh-token'), 'aad');
    $logged = [];
    Log::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });
    $new = ringSealer(null, 'k1:'.base64_encode(str_repeat("\x09", 32)), 'k1');
    expect(fn () => $new->open($sealed, 'aad'))->toThrow(SealRefused::class);
    $all = implode("\n", $logged);
    expect($all)->toContain('secret.kid_unknown')->toContain('k0')->not->toContain('refresh')
        ->not->toContain(base64_encode(str_repeat("\x07", 32)))->not->toContain(base64_encode(str_repeat("\x09", 32)));
});
