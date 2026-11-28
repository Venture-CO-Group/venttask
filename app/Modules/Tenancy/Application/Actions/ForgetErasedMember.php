<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * spec 18 (H33): an erased account leaves every workspace — the membership row, its project
 * memberships and saved views (ProjectMemberships::forget) — with an audit line in each. Its tasks
 * and comments stay with the workspace.
 */
final class ForgetErasedMember
{
    private const ACTOR = 'system:ventsso';

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly ProjectMemberships $projects,
        private readonly AuditLog $audit,
    ) {}

    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $memberships = $owner->table('workspace_members')->where('sub', $event->sub)->pluck('role', 'workspace_id')->all();
        foreach ($memberships as $workspaceId => $role) {
            $workspaceId = trim((string) $workspaceId);
            $system = WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner');
            $this->scope->run($system, function () use ($system, $event, $workspaceId, $role): void {
                $this->projects->forget($system, $event->sub);
                DB::table('workspace_members')->where('sub', $event->sub)->delete();
                $this->audit->record('membership.removed', $workspaceId, 'member', $event->sub, ['role' => $role], ['reason' => 'account_erased'], self::ACTOR);
            });
        }
    }
}
