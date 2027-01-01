<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Projects\Domain\Contracts\ProjectImports;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Tasks\Domain\Contracts\TaskImports;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Someone the import invited has joined (Figma 118:9633: "they will be assigned when they join"):
 * their imported tasks that are still unassigned become theirs; where the source had several people
 * on the task, they are added beside the others (M8.1).
 */
final class AssignOnJoin
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AccountSettings $accounts,
        private readonly TaskImports $tasks,
        private readonly MembershipRole $roles,
        private readonly ProjectImports $projects,
        private readonly ProjectMemberships $memberships,
    ) {}

    public function handle(MemberJoined $event): void
    {
        $email = $this->accounts->email($event->sub);
        if ($email === null) {
            return;
        }
        $system = WorkspaceContext::scoped('system:import', $event->workspaceId, 'owner');
        $this->scope->run($system, function () use ($event, $email, $system): void {
            // Only a member takes over tasks (a guest is never handed a task of a project not shared with them).
            if (! in_array($this->roles->of($event->sub, $event->workspaceId), ['owner', 'admin', 'member'], true)) {
                return;
            }
            $pending = $this->db->table('import_pending_assignees')->where('email', mb_strtolower($email))->get(['task_id', 'project_id', 'additional']);
            // Someone who came in through the invite link was not invited by name (M5.6 security B1):
            // they get the tasks of open projects only; a private project waits for an invitation.
            if ($event->via !== 'invitation') {
                $pending = $pending->reject(fn (object $row): bool => $row->project_id !== null && $this->projects->isPrivate(trim((string) $row->project_id)))->values();
            }
            if ($pending->isEmpty()) {
                return;
            }
            // The person must see their task: in a private project they become a member (a role is never lowered).
            foreach ($pending->pluck('project_id')->filter()->unique() as $projectId) {
                if ($this->projects->isPrivate(trim((string) $projectId))) {
                    $this->memberships->ensureMember($system, trim((string) $projectId), $event->sub, 'editor');
                }
            }
            [$beside, $alone] = $pending->partition(fn (object $row): bool => (bool) $row->additional)
                ->map(fn ($rows): array => $rows->pluck('task_id')->map(fn ($id): string => trim((string) $id))->unique()->values()->all())->all();
            $this->tasks->assign($system, $alone, $event->sub);
            $this->tasks->addAssignee($system, $beside, $event->sub);
            $this->db->table('import_pending_assignees')->where('email', mb_strtolower($email))->whereIn('task_id', $pending->pluck('task_id')->all())->delete();
        });
    }
}
