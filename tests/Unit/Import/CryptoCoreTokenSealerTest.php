<?php

declare(strict_types=1);

use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Import\Infrastructure\CryptoCoreTokenSealer;
use Tests\TestCase;

uses(TestCase::class);

/*
 * ADR-0010 on the real @venture/crypto-core (its own KATs live in that library: XChaCha20-Poly1305
 * draft A.3.1, the key-wrap vector). Here: the composition — a sealed token opens only for its run,
 * with its key-encryption key, and a changed byte never yields a token.
 */
function sealer(?string $kek = null): CryptoCoreTokenSealer
{
    config(['venttask.crypto.library' => (string) getenv('CRYPTO_CORE_LIBRARY'), 'venttask.crypto.token_kek' => $kek ?? base64_encode(str_repeat("\x07", 32))]);

    return CryptoCoreTokenSealer::fromConfig();
}

it('seals and opens a token for its own run only', function () {
    $sealer = sealer();
    expect($sealer->available())->toBeTrue();
    $sealed = $sealer->seal(new SecretToken('2/123/secret-token'), 'venttask:import:ws:run-a');
    expect($sealed)->not->toContain('secret-token')
        ->and($sealer->open($sealed, 'venttask:import:ws:run-a')->reveal())->toBe('2/123/secret-token')
        ->and($sealer->seal(new SecretToken('2/123/secret-token'), 'venttask:import:ws:run-a'))->not->toBe($sealed); // a fresh data key each time
    expect(fn () => $sealer->open($sealed, 'venttask:import:ws:run-b'))->toThrow(ImportRefused::class);
});

it('opens nothing with another key-encryption key or after a changed byte', function () {
    $sealed = sealer()->seal(new SecretToken('2/123/secret-token'), 'aad');
    expect(fn () => sealer(base64_encode(str_repeat("\x08", 32)))->open($sealed, 'aad'))->toThrow(ImportRefused::class);
    $envelope = json_decode((string) base64_decode($sealed), true);
    $ct = base64_decode($envelope['ct']);
    $ct[10] = chr(ord($ct[10]) ^ 1);
    $envelope['ct'] = base64_encode($ct);
    expect(fn () => sealer()->open(base64_encode((string) json_encode($envelope)), 'aad'))->toThrow(ImportRefused::class);
});

it('is not available without a 32-byte key-encryption key', function () {
    expect(sealer('')->available())->toBeFalse()->and(sealer(base64_encode('short'))->available())->toBeFalse();
});

it('never shows the token in a dump, JSON, a string or a queued payload', function () {
    $token = new SecretToken('2/123/secret-token');
    expect(print_r($token, true))->not->toContain('secret')
        ->and(json_encode(['t' => $token]))->not->toContain('secret')
        ->and((string) $token)->toBe('[token]')
        ->and(fn () => serialize($token))->toThrow(LogicException::class);
});
