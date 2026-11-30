<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\CloudDrive;

use App\Modules\Files\Domain\CloudDrive\CloudDriveAccess;
use App\Modules\Files\Domain\CloudDrive\CloudDriveGrant;
use App\Modules\Files\Domain\CloudDrive\CloudDriveItem;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Platform\Domain\Secret;
use Illuminate\Support\Facades\Log;

/**
 * M6.8 G1 until Google is set up (GOOGLE_DRIVE_LIVE=false, HUMAN-QUEUE H38): nothing connects and no
 * new link is made; the admin page says "Waiting for Google credentials". Links already on tasks stay.
 */
final class NullCloudDriveLinker implements CloudDriveLinker
{
    public function provider(): string
    {
        return 'google';
    }

    public function available(): bool
    {
        return false;
    }

    public function pickerConfig(): array
    {
        throw CloudDriveRefused::unavailable();
    }

    public function authorizationUrl(string $state, string $codeChallenge, ?string $loginHint): string
    {
        Log::info('drive.linker_missing', ['event' => 'drive.linker_missing', 'todo' => 'Google Cloud OAuth client + Picker key — HUMAN-QUEUE H38']);

        throw CloudDriveRefused::unavailable();
    }

    public function exchange(string $code, Secret $verifier): CloudDriveGrant
    {
        throw CloudDriveRefused::unavailable();
    }

    public function accessToken(Secret $refreshToken): CloudDriveAccess
    {
        throw CloudDriveRefused::unavailable();
    }

    public function item(CloudDriveAccess $access, string $id): ?CloudDriveItem
    {
        throw CloudDriveRefused::unavailable();
    }

    public function revoke(Secret $token): void
    {
        // Nothing was ever granted through this driver.
    }
}
