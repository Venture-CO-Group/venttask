<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Infrastructure\CryptoCoreSecretSealer;
use Tests\TestCase;
use Venture\Crypto\VentureCrypto;

uses(TestCase::class);

/*
 * ADR-0019 known-answer tests on the real @venture/crypto-core (venture-security: crypto needs KATs).
 * The vectors in tests/Fixtures/kek-rotation/vectors.json were made once and are never regenerated:
 * (1) the v1 Asana KAT opens as k0; (2) a v2 vector with a fixed ring and a fixed data key opens to its
 * plaintext; (3) the v1 vector re-wrapped is v2/k1 with the same ct and opens with k1 alone;
 * (4) a swapped kid, another row's aad and a truncated dek are refused.
 */
function katVectors(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/kek-rotation/vectors.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @param array<string, string> $keks kid => base64 key */
function katSealer(array $keks, string $active, ?string $legacy = null): CryptoCoreSecretSealer
{
    $ring = implode(',', array_map(fn (string $kid, string $key): string => "{$kid}:{$key}", array_keys($keks), $keks));
    config([
        'venttask.crypto.library' => (string) getenv('CRYPTO_CORE_LIBRARY'),
        'venttask.crypto.token_kek' => $legacy,
        'venttask.crypto.token_keks' => $ring,
        'venttask.crypto.token_kek_active' => $active,
    ]);

    return CryptoCoreSecretSealer::fromConfig();
}

/** @return array<string, mixed> */
function katEnvelope(string $sealed): array
{
    return json_decode((string) base64_decode($sealed, true), true, flags: JSON_THROW_ON_ERROR);
}

it('(1) opens the v1 Asana KAT as k0 — from the legacy single key and from the ring', function () {
    $kat = katVectors();
    $legacy = katSealer([], 'k0', $kat['keks']['k0']);
    expect($legacy->keyIdOf($kat['v1']['envelope']))->toBe('k0')
        ->and($legacy->open($kat['v1']['envelope'], $kat['v1']['aad'])->reveal())->toBe($kat['v1']['plaintext']);
    $ring = katSealer(['k0' => $kat['keks']['k0'], 'k1' => $kat['keks']['k1']], 'k1');
    expect($ring->open($kat['v1']['envelope'], $kat['v1']['aad'])->reveal())->toBe($kat['v1']['plaintext'])
        ->and($ring->needsRewrap($kat['v1']['envelope']))->toBeTrue();
});

it('(2) opens the fixed v2 vector to its plaintext, and its dek unwraps to the fixed data key', function () {
    $kat = katVectors();
    $sealer = katSealer(['k0' => $kat['keks']['k0'], 'k1' => $kat['keks']['k1']], 'k1');
    expect($sealer->open($kat['v2']['envelope'], $kat['v2']['aad'])->reveal())->toBe($kat['v2']['plaintext'])
        ->and($sealer->keyIdOf($kat['v2']['envelope']))->toBe('k1')
        ->and($sealer->needsRewrap($kat['v2']['envelope']))->toBeFalse();
    $envelope = katEnvelope($kat['v2']['envelope']);
    expect(array_keys($envelope))->toBe(['v', 'kid', 'dek', 'ct'])->and($envelope['v'])->toBe(2);
    $crypto = new VentureCrypto((string) getenv('CRYPTO_CORE_LIBRARY'));
    expect($crypto->unwrapKey((string) base64_decode($kat['keks']['k1']), (string) base64_decode($envelope['dek'])))->toBe((string) base64_decode($kat['v2']['dek']));
});

it('(3) re-wraps the v1 vector to v2/k1: the ct bytes stay, it opens with k1 alone, like the fixed rewrapped vector', function () {
    $kat = katVectors();
    $both = katSealer(['k0' => $kat['keks']['k0'], 'k1' => $kat['keks']['k1']], 'k1');
    $rewrapped = $both->rewrap($kat['v1']['envelope'], $kat['v1']['aad']);
    $after = katEnvelope($rewrapped);
    expect($after['v'])->toBe(2)->and($after['kid'])->toBe('k1')
        ->and($after['ct'])->toBe(katEnvelope($kat['v1']['envelope'])['ct'])
        ->and($after['ct'])->toBe(katEnvelope($kat['rewrapped_v1']['envelope'])['ct'])
        ->and($both->needsRewrap($rewrapped))->toBeFalse();

    $crypto = new VentureCrypto((string) getenv('CRYPTO_CORE_LIBRARY'));
    $k1 = (string) base64_decode($kat['keks']['k1']);
    expect($crypto->unwrapKey($k1, (string) base64_decode($after['dek'])))
        ->toBe($crypto->unwrapKey($k1, (string) base64_decode(katEnvelope($kat['rewrapped_v1']['envelope'])['dek'])));

    $onlyK1 = katSealer(['k1' => $kat['keks']['k1']], 'k1');
    expect($onlyK1->open($rewrapped, $kat['v1']['aad'])->reveal())->toBe($kat['v1']['plaintext'])
        ->and($onlyK1->open($kat['rewrapped_v1']['envelope'], $kat['rewrapped_v1']['aad'])->reveal())->toBe($kat['rewrapped_v1']['plaintext']);
    expect(fn () => $onlyK1->open($kat['v1']['envelope'], $kat['v1']['aad']))->toThrow(SealRefused::class);
});

it('(4) refuses a swapped kid, another row\'s aad, a truncated dek and an unknown kid', function () {
    $kat = katVectors();
    $sealer = katSealer(['k0' => $kat['keks']['k0'], 'k1' => $kat['keks']['k1']], 'k1');
    $envelope = katEnvelope($kat['v2']['envelope']);
    $forge = fn (array $changes): string => base64_encode((string) json_encode(array_merge($envelope, $changes)));

    expect(fn () => $sealer->open($forge(['kid' => 'k0']), $kat['v2']['aad']))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->open($kat['v2']['envelope'], 'venttask:oauth:google:other-sub:01KATV2000000000000000000'))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->open($forge(['dek' => base64_encode(substr((string) base64_decode($envelope['dek']), 0, 40))]), $kat['v2']['aad']))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->open($forge(['kid' => 'k9']), $kat['v2']['aad']))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->open($forge(['kid' => 'K1!']), $kat['v2']['aad']))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->open($forge(['v' => 1]), $kat['v2']['aad']))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->rewrap($kat['v1']['envelope'], 'venttask:import:kat:other'))->toThrow(SealRefused::class);
});
