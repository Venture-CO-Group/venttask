<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * M6.0 B10: `php artisan venttask:files:check` tells whether attachments can work on this box —
 * driver and config, the bucket with the app's own key, a presigned URL on the public endpoint, the
 * browser's CORS preflight from APP_URL, and the CSP of the live page. Never prints a secret.
 */
beforeEach(function () {
    app()->instance(FileStorage::class, new FakeFileStorage);
    config([
        'app.url' => 'https://task.ventureco.app',
        'venttask.drivers.file_storage' => 's3',
        'venttask.files.s3' => [
            'endpoint' => 'https://fake-storage.test', 'public_endpoint' => 'https://fake-storage.test', 'region' => 'eu-central-2',
            'bucket' => 'venttask-prod', 'key' => 'AKIDSECRETKEY', 'secret' => 'very-secret-value', 'path_style' => true, 'deprecated' => [],
        ],
    ]);
});

function corsOk(): void
{
    Http::fake([
        'https://fake-storage.test/*' => fn (Request $r) => Http::response('', 200, [
            'Access-Control-Allow-Origin' => 'https://task.ventureco.app',
            'Access-Control-Allow-Methods' => 'GET, PUT, HEAD',
            'Access-Control-Allow-Headers' => 'content-type',
        ]),
        'https://task.ventureco.app/*' => Http::response('', 200, ['Content-Security-Policy' => "default-src 'self'; connect-src 'self' wss://task.ventureco.app https://fake-storage.test; img-src 'self' data: blob: https://fake-storage.test"]),
    ]);
}

it('passes when everything is in place, and sends the preflight from the app origin', function () {
    corsOk();
    $this->artisan('venttask:files:check')
        ->expectsOutputToContain('bucket')
        ->expectsOutputToContain('All file storage checks passed')
        ->doesntExpectOutputToContain('very-secret-value')
        ->doesntExpectOutputToContain('AKIDSECRETKEY')
        ->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'OPTIONS'
        && $r->hasHeader('Origin', 'https://task.ventureco.app')
        && $r->hasHeader('Access-Control-Request-Method', 'PUT')
        && $r->hasHeader('Access-Control-Request-Headers', 'content-type'));
    Http::assertSent(fn (Request $r) => $r->method() === 'OPTIONS' && $r->hasHeader('Access-Control-Request-Method', 'GET'));
});

it('fails on the driver being off, with what to do', function () {
    config(['venttask.drivers.file_storage' => 'off']);
    $this->artisan('venttask:files:check')->expectsOutputToContain('FILE_STORAGE_DRIVER=s3')->assertFailed();
});

it('fails on missing config, naming the variables', function () {
    config(['venttask.files.s3.secret' => null, 'venttask.files.s3.bucket' => null]);
    $this->artisan('venttask:files:check')->expectsOutputToContain('FILES_S3_BUCKET, FILES_S3_SECRET')->assertFailed();
});

it('fails when the bucket CORS does not allow the app origin', function () {
    Http::fake([
        'https://fake-storage.test/*' => Http::response('', 403),
        'https://task.ventureco.app/*' => Http::response('', 200, ['Content-Security-Policy' => "connect-src 'self' https://fake-storage.test; img-src https://fake-storage.test"]),
    ]);
    $this->artisan('venttask:files:check')->expectsOutputToContain('CORS PUT')->expectsOutputToContain('origin https://task.ventureco.app, methods PUT GET HEAD')->assertFailed();
});

it('fails when the CSP does not let the browser reach the store', function () {
    Http::fake([
        'https://fake-storage.test/*' => Http::response('', 200, ['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Methods' => 'GET, PUT']),
        'https://task.ventureco.app/*' => Http::response('', 200, ['Content-Security-Policy' => "default-src 'self'; connect-src 'self'; img-src 'self'"]),
    ]);
    $this->artisan('venttask:files:check')->expectsOutputToContain('FILES_S3_PUBLIC_ENDPOINT')->assertFailed();
});

it('warns about deprecated WASABI_* names', function () {
    corsOk();
    config(['venttask.files.s3.deprecated' => ['WASABI_KEY']]);
    $this->artisan('venttask:files:check')->expectsOutputToContain('WASABI_KEY')->assertSuccessful();
});

it('logs a warning (names only) when the s3 store is built from deprecated WASABI_* names', function () {
    Cache::forget('venttask:files:deprecated-env-warned');
    Log::spy();
    app()->forgetInstance(FileStorage::class);
    config(['venttask.files.s3.deprecated' => ['WASABI_SECRET']]);

    app(FileStorage::class);

    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn (string $message, array $context) => $context === ['event' => 'files.deprecated_env', 'names' => ['WASABI_SECRET']]);
});
