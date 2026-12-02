<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\PresignedUpload;
use App\Modules\Files\Domain\WorkspacePrefix;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use DateTimeImmutable;
use RuntimeException;

/**
 * Wasabi EU (ADR-0006) — any S3 API. Two clients: one for the app's own calls (inside the network),
 * one only for signing URLs that browsers use (its public address). Keys carry no file name.
 */
final class WasabiS3Storage implements FileStorage
{
    public function __construct(
        private readonly S3Client $client,
        private readonly S3Client $signer,
        private readonly string $bucket,
    ) {}

    /** @param  array{endpoint: string|null, public_endpoint: string|null, region: string, bucket: string, key: string|null, secret: string|null, path_style: bool}  $config */
    public static function fromConfig(array $config): self
    {
        $make = fn (?string $endpoint): S3Client => new S3Client(array_filter([
            'version' => 'latest',
            'region' => $config['region'],
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => $config['path_style'],
            'credentials' => ['key' => (string) $config['key'], 'secret' => (string) $config['secret']],
        ], fn ($v) => $v !== null));

        return new self($make($config['endpoint']), $make($config['public_endpoint'] ?? $config['endpoint']), $config['bucket']);
    }

    public function presignUpload(string $key, string $mimeType, int $bytes): PresignedUpload
    {
        // The type is signed (the length is not: SigV4 leaves Content-Length out); one key, five minutes.
        // The size is checked on complete, and what is kept is a copy the browser cannot reach.
        $command = $this->signer->getCommand('PutObject', ['Bucket' => $this->bucket, 'Key' => $key, 'ContentType' => $mimeType, 'ContentLength' => $bytes]);
        $expires = new DateTimeImmutable('+'.$this->ttl().' seconds');
        $request = $this->signer->createPresignedRequest($command, $expires);

        return new PresignedUpload($key, (string) $request->getUri(), ['Content-Type' => $mimeType], $expires);
    }

    public function exists(string $key): bool
    {
        return $this->stat($key) !== null;
    }

    public function stat(string $key): ?array
    {
        try {
            $head = $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return null;
            }
            throw $e;
        }

        return ['bytes' => (int) $head['ContentLength'], 'mime' => (string) ($head['ContentType'] ?? 'application/octet-stream')];
    }

    public function presignDownload(string $key, string $downloadName, int $ttlSeconds): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $downloadName) ?: 'download';
        $command = $this->signer->getCommand('GetObject', [
            'Bucket' => $this->bucket,
            'Key' => $key,
            'ResponseContentDisposition' => 'attachment; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($downloadName),
        ]);

        return (string) $this->signer->createPresignedRequest($command, '+'.$ttlSeconds.' seconds')->getUri();
    }

    public function presignPreview(string $key, int $ttlSeconds): string
    {
        $command = $this->signer->getCommand('GetObject', ['Bucket' => $this->bucket, 'Key' => $key, 'ResponseContentDisposition' => 'inline']);

        return (string) $this->signer->createPresignedRequest($command, '+'.$ttlSeconds.' seconds')->getUri();
    }

    public function get(string $key): string
    {
        return (string) $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $key])['Body'];
    }

    public function put(string $key, string $contents, string $mimeType): void
    {
        $this->client->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $contents, 'ContentType' => $mimeType]);
    }

    public function delete(string $key): void
    {
        $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
    }

    /**
     * The production bucket keeps versions (H3): a plain delete only adds a delete marker. Every version
     * and every delete marker under the workspace's prefix goes (ListObjectVersions + DeleteObjects with
     * VersionId), in batches of 1000. Then whatever is still listed as a current object (an S3 stand-in
     * without versions, or an object written meanwhile) is deleted too, and the prefix is listed again
     * until nothing is left.
     */
    public function deleteWorkspace(string $workspaceId): void
    {
        $prefix = WorkspacePrefix::of($workspaceId);
        for ($pass = 1; $pass <= 5; $pass++) {
            $versions = [];
            foreach ($this->client->getPaginator('ListObjectVersions', ['Bucket' => $this->bucket, 'Prefix' => $prefix]) as $page) {
                foreach ([...($page['Versions'] ?? []), ...($page['DeleteMarkers'] ?? [])] as $version) {
                    if (is_string($version['Key'] ?? null) && str_starts_with($version['Key'], $prefix)) {
                        $versions[] = ['Key' => $version['Key'], 'VersionId' => (string) ($version['VersionId'] ?? 'null')];
                    }
                }
            }
            $this->deleteBatches($versions);

            $current = [];
            foreach ($this->client->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => $prefix]) as $page) {
                foreach ($page['Contents'] ?? [] as $object) {
                    if (is_string($object['Key'] ?? null) && str_starts_with($object['Key'], $prefix)) {
                        $current[] = ['Key' => $object['Key']];
                    }
                }
            }
            if ($current === []) {
                return;
            }
            $this->deleteBatches($current); // on a versioned bucket this leaves markers: the next pass takes them
        }
        throw new RuntimeException('Objects keep appearing under a purged workspace\'s prefix.');
    }

    /** @param  list<array{Key: string, VersionId?: string}>  $objects */
    private function deleteBatches(array $objects): void
    {
        foreach (array_chunk($objects, 1000) as $chunk) {
            $result = $this->client->deleteObjects(['Bucket' => $this->bucket, 'Delete' => ['Objects' => $chunk, 'Quiet' => true]]);
            if (! empty($result['Errors'])) {
                throw new RuntimeException('The storage refused to delete '.count($result['Errors']).' object(s) of a workspace.');
            }
        }
    }

    public function copy(string $fromKey, string $toKey): void
    {
        // The type is carried over explicitly: not every S3 API keeps it on a plain copy.
        $type = $this->stat($fromKey)['mime'] ?? 'application/octet-stream';
        $this->client->copyObject([
            'Bucket' => $this->bucket, 'Key' => $toKey, 'CopySource' => $this->bucket.'/'.str_replace('%2F', '/', rawurlencode($fromKey)),
            'MetadataDirective' => 'REPLACE', 'ContentType' => $type,
        ]);
    }

    /** Ensures the bucket exists (local stand-in and tests; production buckets are made by hand, H3). */
    public function ensureBucket(): void
    {
        if (! $this->client->doesBucketExistV2($this->bucket)) {
            $this->client->createBucket(['Bucket' => $this->bucket]);
        }
    }

    private function ttl(): int
    {
        return (int) config('venttask.files.presign_seconds', 300);
    }
}
