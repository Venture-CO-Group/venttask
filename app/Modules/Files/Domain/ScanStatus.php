<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain;

enum ScanStatus: string
{
    case Pending = 'pending';
    case Clean = 'clean';
    case Infected = 'infected';
    case Unscanned = 'unscanned';

    public function allowsPreview(): bool
    {
        return $this === self::Clean;
    }

    public function allowsDownload(): bool
    {
        return $this === self::Clean || $this === self::Unscanned; // pending: not before the scan
    }
}
