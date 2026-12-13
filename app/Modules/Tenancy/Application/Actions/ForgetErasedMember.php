<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MembershipChanged;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * spec 18 (H33): an erased account leaves every workspace — the membership row, its project
 * memberships and saved views (ProjectMemberships::forget) — with an audit line in each. Its tasks
 * and comments stay with the workspace. A workspace whose only owner it was is handed to the
 * longest-standing admin, else member (spec 7.1: exactly one owner; M5 security review S1), in
 * ventSSO first. Invitations made out to the address go too.
 */
final class ForgetErasedMember
{
    private const ACTOR = 'system:ventsso';

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly ProjectMemberships $projects,
        private readonly AuditLog $audit,
        private readonly IdentityDirectory $directory,
    ) {}

    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $memberships = $owner->table('workspace_members')->where('sub', $event->sub)->pluck('role', 'workspace_id')->all();
        foreach ($memberships as $workspaceId => $role) {
            $workspaceId = trim((string) $workspaceId);
            $system = WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner');
            $this->scope->run($system, function () use ($system, $event, $workspaceId, $role): void {
                if ($role === 'owner' && DB::table('workspace_members')->where('role', 'owner')->where('sub', '!=', $event->sub)->doesntExist()) {
                    $this->handOver($workspaceId, $event->sub);
                }
                $this->projects->forget($system, $event->sub);
                DB::table('workspace_members')->where('sub', $event->sub)->delete();
                $this->audit->record('membership.removed', $workspaceId, 'member', $event->sub, ['role' => $role], ['reason' => 'account_erased'], self::ACTOR);
            });
            event(new MembershipChanged($workspaceId)); // the seat count (Billing) moves; no MemberLeft: nothing of theirs is revoked here
        }
        if ($event->email !== null && $event->email !== '') {
            $owner->table('invitations')->whereRaw('lower(email) = ?', [mb_strtolower($event->email)])->delete();
        }
    }

    /** The longest-standing admin, else member, becomes the owner (ventSSO first). */
    private function handOver(string $workspaceId, string $erasedSub): void
    {
        $next = DB::table('workspace_members')->where('sub', '!=', $erasedSub)->whereIn('role', ['admin', 'member'])
            ->orderByRaw("case role when 'admin' then 0 else 1 end")->orderBy('created_at')->value('sub');
        if (! is_string($next)) {
            return; // nobody else: the workspace keeps its content and waits (its deletion is the owner's, H38)
        }
        $orgId = (string) DB::table('workspaces')->where('id', $workspaceId)->value('org_id');
        $this->directory->changeRole($orgId, $next, 'owner');
        $previous = (string) DB::table('workspace_members')->where('sub', $next)->value('role');
        DB::table('workspace_members')->where('sub', $next)->update(['role' => 'owner', 'updated_at' => now()]);
        $this->audit->record('member.ownership_transferred', $workspaceId, 'member', $next, ['role' => $previous], ['role' => 'owner', 'from' => $erasedSub, 'reason' => 'account_erased'], self::ACTOR);
    }
}
