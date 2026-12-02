<?php

declare(strict_types=1);

use App\Modules\Files\Infrastructure\WasabiS3Storage;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;

/*
 * M6.12 review S2: the production Wasabi bucket keeps versions (HUMAN-QUEUE H3), where a plain delete
 * only adds a delete marker. Erasing a workspace removes every version and every delete marker under
 * its "{ULID}/" prefix (DeleteObjects with VersionId) — never anything outside it. The local S3
 * stand-in has no versioning, so this runs against the SDK's mock handler.
 */
it('deletes every version and delete marker under the workspace prefix, then lists again until nothing is left', function () {
    $workspace = '01JZZZZZZZZZZZZZZZZZZZZZZZ';
    $calls = [];
    $mock = new MockHandler;
    $record = function (CommandInterface $command) use (&$calls): void {
        $calls[] = [$command->getName(), $command->toArray()];
    };
    // Pass 1: two versions of one object, a delete marker over another; one stray key outside the prefix.
    $mock->append(function (CommandInterface $c) use ($record, $workspace) {
        $record($c);

        return new Result([
            'Versions' => [['Key' => "{$workspace}/t/a", 'VersionId' => 'v2'], ['Key' => "{$workspace}/t/a", 'VersionId' => 'v1'], ['Key' => '01JOTHER/x', 'VersionId' => 'o1']],
            'DeleteMarkers' => [['Key' => "{$workspace}/t/b", 'VersionId' => 'm1']],
        ]);
    });
    $mock->append(function (CommandInterface $c) use ($record) {
        $record($c);

        return new Result([]);
    }); // DeleteObjects
    $mock->append(function (CommandInterface $c) use ($record) {
        $record($c);

        return new Result(['Contents' => []]);
    }); // ListObjectsV2: nothing current left
    $client = new S3Client(['version' => 'latest', 'region' => 'eu-central-2', 'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $mock]);

    (new WasabiS3Storage($client, $client, 'venttask-prod'))->deleteWorkspace($workspace);

    expect(array_column($calls, 0))->toBe(['ListObjectVersions', 'DeleteObjects', 'ListObjectsV2'])
        ->and($calls[0][1]['Prefix'])->toBe("{$workspace}/")
        ->and($calls[1][1]['Delete']['Objects'])->toBe([
            ['Key' => "{$workspace}/t/a", 'VersionId' => 'v2'],
            ['Key' => "{$workspace}/t/a", 'VersionId' => 'v1'],
            ['Key' => "{$workspace}/t/b", 'VersionId' => 'm1'],
        ]);
});

it('fails the purge step when the storage refuses a delete', function () {
    $workspace = '01JZZZZZZZZZZZZZZZZZZZZZZZ';
    $mock = new MockHandler([
        new Result(['Versions' => [['Key' => "{$workspace}/t/a", 'VersionId' => 'v1']]]),
        new Result(['Errors' => [['Key' => "{$workspace}/t/a", 'Code' => 'AccessDenied']]]),
    ]);
    $client = new S3Client(['version' => 'latest', 'region' => 'eu-central-2', 'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $mock]);

    expect(fn () => (new WasabiS3Storage($client, $client, 'venttask-prod'))->deleteWorkspace($workspace))->toThrow(RuntimeException::class);
});

it('refuses anything but a workspace ULID as the prefix', function () {
    $client = new S3Client(['version' => 'latest', 'region' => 'eu-central-2', 'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => new MockHandler]);
    $storage = new WasabiS3Storage($client, $client, 'venttask-prod');

    expect(fn () => $storage->deleteWorkspace(''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $storage->deleteWorkspace('01J/../'))->toThrow(InvalidArgumentException::class);
});
