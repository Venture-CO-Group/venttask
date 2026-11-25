<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\PresignedUpload;
use DateTimeImmutable;
use InvalidArgumentException;

class FakeFileStorage implements FileStorage
{
    /** @var array<string, array{mime: string, bytes: int}> */
    private array $objects = [];

    public function presignUpload(string $key, string $mimeType, int $bytes): PresignedUpload
    {
        $this->objects[$key] = ['mime' => $mimeType, 'bytes' => $bytes];

        return new PresignedUpload(
            key: $key,
            url: 'https://fake-storage.test/upload/'.rawurlencode($key),
            headers: ['Content-Type' => $mimeType],
            expiresAt: new DateTimeImmutable('+5 minutes'),
        );
    }

    public function exists(string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function presignDownload(string $key, string $downloadName, int $ttlSeconds): string
    {
        if (! $this->exists($key)) {
            throw new InvalidArgumentException('Unknown object.');
        }

        return 'https://fake-storage.test/download/'.rawurlencode($key)
            .'?disposition=attachment&filename='.rawurlencode($downloadName).'&ttl='.$ttlSeconds;
    }

    public function delete(string $key): void
    {
        unset($this->objects[$key]);
    }

    public function copy(string $fromKey, string $toKey): void
    {
        if (! $this->exists($fromKey)) {
            throw new InvalidArgumentException('Unknown object.');
        }

        $this->objects[$toKey] = $this->objects[$fromKey];
    }
}
