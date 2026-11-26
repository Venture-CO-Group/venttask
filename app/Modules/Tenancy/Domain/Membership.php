<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

final readonly class Membership
{
    public const ROLES = ['owner', 'admin', 'member', 'guest'];

    public function __construct(
        public string $workspaceId,
        public string $orgId,
        public string $slug,
        public string $name,
        public string $role,
    ) {}
}
