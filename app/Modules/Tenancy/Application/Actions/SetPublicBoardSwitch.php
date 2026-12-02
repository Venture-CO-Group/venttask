<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.9 (ADR-0023; Figma 167:26634 "Allow public board links"): owners and admins allow or forbid
 * public board links in the workspace. Off deletes nothing: every link answers 404 until the
 * switch is on again (the token lookup reads the switch). Audited (before → after).
 */
final class SetPublicBoardSwitch
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
    ) {}

    public function handle(WorkspaceContext $context, bool $enabled): bool
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context, $enabled): bool {
            $workspace = (string) $context->workspaceId;
            $before = (bool) $this->db->table('workspaces')->where('id', $workspace)->lockForUpdate()->value('public_board_links');
            if ($before !== $enabled) {
                $this->db->table('workspaces')->where('id', $workspace)->update(['public_board_links' => $enabled, 'updated_at' => now()]);
                $this->audit->record('workspace.public_boards_changed', $workspace, 'workspace', $workspace, ['enabled' => $before], ['enabled' => $enabled], $context->sub);
            }

            return $enabled;
        });
    }
}
