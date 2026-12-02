<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Files\Infrastructure\WasabiS3Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * The FileStorage contract (ADR-0006): the same behaviour from the fake and from a real S3 API
 * (Wasabi in production; locally / in CI an S3 stand-in, skipped when none is reachable).
 */
function s3UnderTest(): ?WasabiS3Storage
{
    $endpoint = (string) (getenv('FILES_S3_TEST_ENDPOINT') ?: 'http://s3:8333');
    $host = (string) parse_url($endpoint, PHP_URL_HOST);
    $port = (int) (parse_url($endpoint, PHP_URL_PORT) ?: 80);
    if (! @fsockopen($host, $port, $errno, $error, 1.0)) {
        return null;
    }
    $storage = WasabiS3Storage::fromConfig([
        'endpoint' => $endpoint, 'public_endpoint' => $endpoint, 'region' => 'eu-central-2', 'bucket' => 'venttask-contract',
        'key' => (string) (getenv('FILES_S3_TEST_KEY') ?: 'venttask'), 'secret' => (string) (getenv('FILES_S3_TEST_SECRET') ?: 'venttask-local-secret'), 'path_style' => true,
    ]);
    $storage->ensureBucket();

    return $storage;
}

/** Puts bytes the way a browser would: to the presigned URL, with its headers. */
function upload(FileStorage $storage, string $key, string $contents, string $mime): void
{
    $presigned = $storage->presignUpload($key, $mime, strlen($contents));
    if ($storage instanceof FakeFileStorage) {
        $storage->arrive($key, $contents);

        return;
    }
    Http::withHeaders($presigned->headers)->withBody($contents, $mime)->put($presigned->url)->throw();
}

dataset('storages', [
    'fake' => fn () => new FakeFileStorage,
    's3' => fn () => s3UnderTest() ?? test()->markTestSkipped('No S3 stand-in reachable (docker compose --profile files up -d s3).'),
]);

it('takes an upload at a presigned URL that names one object and expires in five minutes', function (FileStorage $storage) {
    $key = '01J/01J/'.bin2hex(random_bytes(8));
    $presigned = $storage->presignUpload($key, 'text/plain', 5);
    expect($presigned->key)->toBe($key)
        ->and($presigned->url)->not->toContain('report.txt') // no file name in the key or the URL
        ->and($presigned->expiresAt->getTimestamp() - time())->toBeLessThanOrEqual(300);

    upload($storage, $key, 'hello', 'text/plain');
    expect($storage->stat($key))->toBe(['bytes' => 5, 'mime' => 'text/plain'])->and($storage->exists($key))->toBeTrue();
})->with('storages');

it('hands out downloads as attachments only, and reads and writes server-side', function (FileStorage $storage) {
    $key = '01J/01J/'.bin2hex(random_bytes(8));
    upload($storage, $key, 'payload', 'text/html');
    $url = $storage->presignDownload($key, 'Árvíztűrő "quote".html', 300);

    if ($storage instanceof FakeFileStorage) {
        expect($url)->toContain('disposition=attachment');
    } else {
        $response = Http::get($url);
        expect($response->body())->toBe('payload')
            ->and($response->header('Content-Disposition'))->toStartWith('attachment;')
            ->and($response->header('Content-Disposition'))->toContain("filename*=UTF-8''%C3%81rv%C3%ADzt%C5%B1r%C5%91");
    }

    $storage->put($key.'.thumb', 'jpeg-bytes', 'image/jpeg');
    expect($storage->get($key.'.thumb'))->toBe('jpeg-bytes');
})->with('storages');

it('copies and deletes', function (FileStorage $storage) {
    $key = '01J/01J/'.bin2hex(random_bytes(8));
    upload($storage, $key, 'abc', 'text/plain');
    $storage->copy($key, 'quarantine/'.$key);
    $storage->delete($key);

    expect($storage->stat($key))->toBeNull()->and($storage->stat('quarantine/'.$key))->toBe(['bytes' => 3, 'mime' => 'text/plain']);
})->with('storages');

it('reports what really arrived, so completing an upload can check it against what was declared', function () {
    $storage = s3UnderTest() ?? test()->markTestSkipped('No S3 stand-in reachable.');
    $key = '01J/01J/'.bin2hex(random_bytes(8));
    $presigned = $storage->presignUpload($key, 'text/plain', 3);
    Http::withHeaders($presigned->headers)->withBody('much longer than three', 'text/plain')->put($presigned->url);

    // Whether the store refuses it or not, the size it reports is the truth the app compares.
    $stat = $storage->stat($key);
    expect($stat === null || $stat['bytes'] !== 3)->toBeTrue();
});

it('erases every object of one workspace and nothing else (M6.12 purge), and refuses any other prefix', function (FileStorage $storage) {
    $workspace = (string) Str::ulid();
    $other = (string) Str::ulid();
    foreach (["{$workspace}/t1/a", "{$workspace}/posts/p1/b", "{$workspace}/exports/e.json", "{$other}/t1/keep"] as $key) {
        $storage->put($key, 'x', 'text/plain');
    }
    $storage->put("{$workspace}/t1/a", 'second version', 'text/plain');

    $storage->deleteWorkspace($workspace);
    $storage->deleteWorkspace($workspace); // idempotent

    expect($storage->exists("{$workspace}/t1/a"))->toBeFalse()
        ->and($storage->exists("{$workspace}/posts/p1/b"))->toBeFalse()
        ->and($storage->exists("{$workspace}/exports/e.json"))->toBeFalse()
        ->and($storage->exists("{$other}/t1/keep"))->toBeTrue();
    expect(fn () => $storage->deleteWorkspace(''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $storage->deleteWorkspace('01J'))->toThrow(InvalidArgumentException::class);
})->with('storages');
