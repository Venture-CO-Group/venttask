<?php

declare(strict_types=1);

use App\Modules\Files\Infrastructure\S3Settings;
use Tests\TestCase;

uses(TestCase::class);

/* M6.0 B10: one env family (FILES_S3_*); the old WASABI_* names are deprecated aliases. */
function envOf(array $values): Closure
{
    return fn (string $name): mixed => $values[$name] ?? null;
}

it('reads FILES_S3_* and reports no deprecated name', function () {
    $s3 = S3Settings::fromEnv(envOf([
        'FILES_S3_ENDPOINT' => 'https://s3.eu-central-2.wasabisys.com', 'FILES_S3_PUBLIC_ENDPOINT' => 'https://s3.eu-central-2.wasabisys.com',
        'FILES_S3_BUCKET' => 'venttask-prod', 'FILES_S3_KEY' => 'k', 'FILES_S3_SECRET' => 's', 'FILES_S3_PATH_STYLE' => 'true',
    ]));

    expect($s3)->toMatchArray(['endpoint' => 'https://s3.eu-central-2.wasabisys.com', 'bucket' => 'venttask-prod', 'key' => 'k', 'secret' => 's', 'path_style' => true, 'region' => 'eu-central-2', 'deprecated' => []]);
});

it('falls back to a WASABI_* name, and names it as deprecated', function () {
    $s3 = S3Settings::fromEnv(envOf(['WASABI_ENDPOINT' => 'https://w.example', 'WASABI_KEY' => 'old', 'FILES_S3_KEY' => 'new', 'WASABI_USE_PATH_STYLE' => 'false']));

    expect($s3['endpoint'])->toBe('https://w.example')
        ->and($s3['key'])->toBe('new')
        ->and($s3['path_style'])->toBeFalse()
        ->and($s3['deprecated'])->toBe(['WASABI_ENDPOINT', 'WASABI_KEY', 'WASABI_USE_PATH_STYLE']);
});

it('lists what is missing for the s3 driver', function () {
    expect(S3Settings::missing(S3Settings::fromEnv(envOf(['FILES_S3_ENDPOINT' => 'https://x', 'FILES_S3_KEY' => 'k']))))
        ->toBe(['FILES_S3_BUCKET', 'FILES_S3_SECRET']);
});
