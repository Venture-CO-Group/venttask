<?php

declare(strict_types=1);

use App\Modules\Api\Domain\ApiTokenFormat;

/*
 * ADR-0020 known-answer vectors: `vtk_` + base62(32 bytes, big-endian, 43 chars zero-padded) +
 * base62(CRC32("vtk_" + body), 6 chars). Computed independently (Python: int.from_bytes + zlib.crc32).
 */
it('encodes known random bytes into the known keys (KAT)', function (string $bytes, string $key) {
    expect(ApiTokenFormat::fromRandom($bytes))->toBe($key)
        ->and(ApiTokenFormat::isWellFormed($key))->toBeTrue()
        ->and(ApiTokenFormat::prefix($key))->toBe(substr($key, 0, 8))
        ->and(ApiTokenFormat::hash($key))->toBe(hash('sha256', $key));
})->with([
    'all zero' => [str_repeat("\x00", 32), 'vtk_00000000000000000000000000000000000000000004BQYWG'],
    'all ones' => [str_repeat("\xff", 32), 'vtk_yhjskwdA6OZ1AL1YmHWZWm8LLG7HjnuCA2j5rOw8Xp11Sln9k'],
    '0x00..0x1f' => [implode('', array_map('chr', range(0, 31))), 'vtk_003aUlTJC7tjlCTQj2uNU3MFagCXG9LRKRcwGkBIDlf3gkEg4'],
]);

it('makes a fresh, well-formed key every time', function () {
    $keys = array_map(fn () => ApiTokenFormat::generate(), range(1, 50));
    expect(array_unique($keys))->toHaveCount(50);
    foreach ($keys as $key) {
        expect($key)->toMatch('/^vtk_[0-9A-Za-z]{49}$/')->and(ApiTokenFormat::isWellFormed($key))->toBeTrue();
    }
});

it('rejects every single-character typo, a wrong prefix, a wrong length and a non-base62 character', function () {
    $key = ApiTokenFormat::fromRandom(implode('', array_map('chr', range(0, 31))));
    for ($i = 4; $i < strlen($key); $i++) {
        $typo = $key;
        $typo[$i] = $key[$i] === 'a' ? 'b' : 'a';
        expect(ApiTokenFormat::isWellFormed($typo))->toBeFalse("position {$i}");
    }
    expect(ApiTokenFormat::isWellFormed('vtq_'.substr($key, 4)))->toBeFalse()
        ->and(ApiTokenFormat::isWellFormed($key.'0'))->toBeFalse()
        ->and(ApiTokenFormat::isWellFormed(substr($key, 0, -1)))->toBeFalse()
        ->and(ApiTokenFormat::isWellFormed(substr($key, 0, -1).'-'))->toBeFalse()
        ->and(fn () => ApiTokenFormat::fromRandom('short'))->toThrow(InvalidArgumentException::class);
});
