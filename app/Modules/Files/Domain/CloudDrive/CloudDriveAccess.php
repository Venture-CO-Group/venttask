<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\CloudDrive;

use App\Modules\Platform\Domain\Secret;
use DateTimeImmutable;

/** A short-lived access token minted from the refresh token; never stored. */
final readonly class CloudDriveAccess
{
    /** @param  list<string>  $scopes */
    public function __construct(public Secret $token, public DateTimeImmutable $expiresAt, public array $scopes = []) {}
}
