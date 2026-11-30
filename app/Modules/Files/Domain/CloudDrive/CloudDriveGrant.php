<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\CloudDrive;

use App\Modules\Platform\Domain\Secret;

/** What an authorization code was traded for: the refresh token, the scopes granted and the account. */
final readonly class CloudDriveGrant
{
    /** @param  list<string>  $scopes */
    public function __construct(
        public Secret $refreshToken,
        public array $scopes,
        public ?string $email,
        public bool $emailVerified,
        /** The Google Workspace domain of the account (the ID token's hd), null for a consumer account. */
        public ?string $domain,
    ) {}
}
