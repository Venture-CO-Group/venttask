<?php

declare(strict_types=1);

use App\Modules\Files\Application\Jobs\ScanFile;
use Tests\TestCase;

uses(TestCase::class);

/** A PNG whose header declares $width × $height (only the header: getimagesize never decodes). */
function pngHeader(int $width, int $height): string
{
    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

    return "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));
}

/* M5.6 security S8: no thumbnail is decoded from a picture that declares too many pixels. */
it('decodes a picture of ordinary size for its thumbnail', function () {
    expect(ScanFile::decodable(pngHeader(4000, 3000)))->toBeTrue();
});

it('refuses a decompression bomb, and anything that is not a picture', function () {
    expect(ScanFile::decodable(pngHeader(30000, 30000)))->toBeFalse()
        ->and(ScanFile::decodable('not an image'))->toBeFalse();
});
