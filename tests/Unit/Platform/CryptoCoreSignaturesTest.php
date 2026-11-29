<?php

declare(strict_types=1);

use App\Modules\Platform\Infrastructure\CryptoCoreSignatures;
use Tests\TestCase;

uses(TestCase::class);

/* M5 security review S6: without the library every signature is invalid — never valid by default. */
it('answers false for anything while crypto-core is not there', function () {
    $signatures = new CryptoCoreSignatures(null);

    expect($signatures->verifyEd25519(str_repeat("\x01", 32), 'message', str_repeat("\x02", 64)))->toBeFalse();
});

it('verifies RFC 8032 TEST 2 through the library, and refuses a tampered signature', function () {
    $signatures = CryptoCoreSignatures::fromConfig();
    $pk = (string) hex2bin('3d4017c3e843895a92b70aa74d1b7ebc9c982ccf2ec4968cc0cd55f12af4660c');
    $sig = (string) hex2bin('92a009a9f0d4cab8720e820b5f642540a2b27b5416503f8fb3762223ebdb69da085ac1e43e15996e458f3613d0f11d8c387b2eaeb4302aeeb00d291612bb0c00');

    expect($signatures->verifyEd25519($pk, "\x72", $sig))->toBeTrue()
        ->and($signatures->verifyEd25519($pk, "\x73", $sig))->toBeFalse();
});
