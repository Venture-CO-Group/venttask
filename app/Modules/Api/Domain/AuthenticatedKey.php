<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

/** A Bearer key that passed every check for this request (never the secret itself). */
final readonly class AuthenticatedKey
{
    public function __construct(
        public string $id,
        public string $workspaceId,
        public string $ownerSub,
        public string $role,
        public string $scope,
    ) {}
}
