<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\CloudDrive;

/** A picked file or folder as the drive's own API describes it (never as the browser claimed). */
final readonly class CloudDriveItem
{
    /** @param  'file'|'folder'  $kind */
    public function __construct(
        public string $id,
        public string $kind,
        public string $name,
        public string $mime,
        public ?string $icon,
        public string $webViewLink,
    ) {}
}
