<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

use InvalidArgumentException;

/**
 * Which workspaces a unit of work may touch. Always computed on the server from the
 * account's memberships (ADR-0002); never built from client input.
 *
 *  - workspace-scoped: exactly one workspace, with the account's role in it
 *  - personal: every workspace the account is an active member of (My Day, Inbox, search)
 */
final readonly class WorkspaceContext
{
    /** @param list<string> $workspaceIds */
    private function __construct(
        public string $sub,
        public array $workspaceIds,
        public ?string $workspaceId,
        public ?string $role,
    ) {
        foreach ($workspaceIds as $id) {
            if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $id) !== 1) {
                throw new InvalidArgumentException('Workspace ids must be ULIDs.');
            }
        }
    }

    public static function scoped(string $sub, string $workspaceId, string $role): self
    {
        return new self($sub, [$workspaceId], $workspaceId, $role);
    }

    /** @param list<string> $workspaceIds */
    public static function personal(string $sub, array $workspaceIds): self
    {
        return new self($sub, array_values(array_unique($workspaceIds)), null, null);
    }

    public function isScoped(): bool
    {
        return $this->workspaceId !== null;
    }
}
