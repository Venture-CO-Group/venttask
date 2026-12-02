<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\PresignedUpload;
use App\Modules\Files\Domain\WorkspacePrefix;
use DateTimeImmutable;
use InvalidArgumentException;

/** In memory, for tests: a presigned upload "arrives" when the test calls arrive(). */
class FakeFileStorage implements FileStorage
{
    /** @var array<string, array{mime: string, bytes: int, contents: string}> */
    private array $objects = [];

    /** @var array<string, array{mime: string, bytes: int}> */
    private array $presigned = [];

    public function presignUpload(string $key, string $mimeType, int $bytes): PresignedUpload
    {
        $this->presigned[$key] = ['mime' => $mimeType, 'bytes' => $bytes];

        return new PresignedUpload(
            key: $key,
            url: 'https://fake-storage.test/upload/'.rawurlencode($key),
            headers: ['Content-Type' => $mimeType],
            expiresAt: new DateTimeImmutable('+5 minutes'),
        );
    }

    /** Test helper: the browser's PUT reached the storage (with these bytes, or as presigned). */
    public function arrive(string $key, ?string $contents = null): void
    {
        $meta = $this->presigned[$key] ?? throw new InvalidArgumentException('Nothing was presigned for this key.');
        $contents ??= str_repeat('x', $meta['bytes']);
        $this->objects[$key] = ['mime' => $meta['mime'], 'bytes' => strlen($contents), 'contents' => $contents];
    }

    public function exists(string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function stat(string $key): ?array
    {
        return isset($this->objects[$key]) ? ['bytes' => $this->objects[$key]['bytes'], 'mime' => $this->objects[$key]['mime']] : null;
    }

    public function presignDownload(string $key, string $downloadName, int $ttlSeconds): string
    {
        if (! $this->exists($key)) {
            throw new InvalidArgumentException('Unknown object.');
        }

        return 'https://fake-storage.test/download/'.rawurlencode($key)
            .'?disposition=attachment&filename='.rawurlencode($downloadName).'&ttl='.$ttlSeconds;
    }

    public function presignPreview(string $key, int $ttlSeconds): string
    {
        if (! $this->exists($key)) {
            throw new InvalidArgumentException('Unknown object.');
        }

        return 'https://fake-storage.test/preview/'.rawurlencode($key).'?ttl='.$ttlSeconds;
    }

    public function get(string $key): string
    {
        return $this->objects[$key]['contents'] ?? throw new InvalidArgumentException('Unknown object.');
    }

    public function put(string $key, string $contents, string $mimeType): void
    {
        $this->objects[$key] = ['mime' => $mimeType, 'bytes' => strlen($contents), 'contents' => $contents];
    }

    public function delete(string $key): void
    {
        unset($this->objects[$key]);
    }

    public function deleteWorkspace(string $workspaceId): void
    {
        $prefix = WorkspacePrefix::of($workspaceId);
        foreach (array_keys($this->objects) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                unset($this->objects[$key]);
            }
        }
    }

    public function copy(string $fromKey, string $toKey): void
    {
        if (! $this->exists($fromKey)) {
            throw new InvalidArgumentException('Unknown object.');
        }

        $this->objects[$toKey] = $this->objects[$fromKey];
    }
}
