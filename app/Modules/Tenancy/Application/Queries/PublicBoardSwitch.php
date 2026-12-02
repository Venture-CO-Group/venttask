<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.9 (ADR-0023): whether the workspace allows public board links (the admin's switch, on by
 * default). Read in the current scope: a workspace the person is not in reads as "off".
 */
final class PublicBoardSwitch
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function enabled(string $workspaceId): bool
    {
        return (bool) $this->db->table('workspaces')->where('id', $workspaceId)->value('public_board_links');
    }

    /**
     * Settings · General: members read the switch, owners and admins change it; guests have no
     * settings (404).
     *
     * @return array{enabled: bool, can_manage: bool}
     */
    public function for(WorkspaceContext $context): array
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return ['enabled' => $this->enabled((string) $context->workspaceId), 'can_manage' => self::canManage($context)];
    }

    public static function canManage(WorkspaceContext $context): bool
    {
        return in_array($context->role, ['owner', 'admin'], true);
    }
}
