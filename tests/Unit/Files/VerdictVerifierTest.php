<?php

declare(strict_types=1);

use App\Modules\Files\Infrastructure\VentSec\Jcs;
use App\Modules\Files\Infrastructure\VentSec\VerdictVerifier;
use Tests\TestCase;

uses(TestCase::class);

/*
 * H7: ventSec's verdict signature, checked on ventSec's independent vectors (known-answer tests:
 * tests/Fixtures/ventsec/scan-verdict.json and jcs.json come from ventSec's generator — both the
 * canonical form and the signatures — not from our code).
 */
function verdictVectors(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/ventsec/scan-verdict.json')), true, 512, JSON_THROW_ON_ERROR);
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function verdictResponse(array $vector, array $override = []): stdClass
{
    $body = json_decode((string) json_encode($vector['payload']), false);
    $body->signature = base64url((string) hex2bin($vector['signature_hex']));
    foreach ($override as $key => $value) {
        $body->{$key} = $value;
    }

    return $body;
}

it('canonicalises byte for byte as ventSec does', function () {
    foreach (verdictVectors()['vectors'] as $vector) {
        expect(Jcs::canonicalize(json_decode((string) json_encode($vector['payload']), false)))->toBe($vector['canonical'], $vector['name']);
    }
    $raw = (string) file_get_contents(base_path('tests/Fixtures/ventsec/jcs.json'));
    foreach (json_decode($raw, false, 512, JSON_THROW_ON_ERROR)->jcs->valid as $case) {
        expect(Jcs::canonicalize($case->input))->toBe($case->canonical, $case->name);
    }
});

it('refuses what it cannot canonicalise instead of rounding it', function () {
    foreach (json_decode((string) file_get_contents(base_path('tests/Fixtures/ventsec/jcs.json')), false, 512, JSON_THROW_ON_ERROR)->jcs->invalid as $case) {
        expect(fn () => Jcs::canonicalize(json_decode($case->json, false, 512, JSON_THROW_ON_ERROR)))->toThrow(InvalidArgumentException::class);
    }
});

it('accepts every vector\'s signature, and ignores transport fields', function () {
    $doc = verdictVectors();
    $key = (string) hex2bin($doc['public_key_hex']);
    foreach ($doc['vectors'] as $vector) {
        expect(app(VerdictVerifier::class)->verify(verdictResponse($vector), $key))->toBeTrue($vector['name']);
    }
    expect(app(VerdictVerifier::class)->verify(verdictResponse($doc['vectors'][0], ['cached' => true, 'declared_ext' => 'pdf']), $key))->toBeTrue();
});

it('rejects any change to a signed field, a missing field, an added ref', function () {
    $doc = verdictVectors();
    $key = (string) hex2bin($doc['public_key_hex']);
    $verifier = app(VerdictVerifier::class);
    foreach (['binary_verdict' => 'infected', 'sha256' => str_repeat('a', 64), 'size' => 1, 'flagged' => true, 'scanned_at' => '2026-10-13T09:14:03.413Z', 'size ' => 68.5] as $field => $value) {
        expect($verifier->verify(verdictResponse($doc['vectors'][0], [trim($field) => $value]), $key))->toBeFalse($field);
    }
    expect($verifier->verify(verdictResponse($doc['vectors'][1], ['binary_verdict' => 'clean', 'verdict' => 'clean']), $key))->toBeFalse();
    $missing = verdictResponse($doc['vectors'][0]);
    unset($missing->steps);
    expect($verifier->verify($missing, $key))->toBeFalse()
        ->and($verifier->verify(verdictResponse($doc['vectors'][1], ['ref' => 'x']), $key))->toBeFalse();
});

it('never accepts another key or a malformed signature — and never throws', function () {
    $doc = verdictVectors();
    $key = (string) hex2bin($doc['public_key_hex']);
    $verifier = app(VerdictVerifier::class);
    $vector = $doc['vectors'][0];
    expect($verifier->verify(verdictResponse($vector), sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())))->toBeFalse()
        ->and($verifier->verify(verdictResponse($vector), 'short'))->toBeFalse();
    $good = verdictResponse($vector)->signature;
    foreach (['', 'not-base64!', str_repeat('A', 86), str_repeat('A', 87), base64url(random_bytes(63)), $good.'==', ['x']] as $bad) {
        expect($verifier->verify(verdictResponse($vector, ['signature' => $bad]), $key))->toBeFalse();
    }
});
