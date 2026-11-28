<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Tasks\Domain\Contracts\TaskImports;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Someone the import invited has joined (Figma 118:9633: "they will be assigned when they join"):
 * their imported tasks that are still unassigned become theirs.
 */
final class AssignOnJoin
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AccountSettings $accounts,
        private readonly TaskImports $tasks,
    ) {}

    public function handle(MemberJoined $event): void
    {
        $email = $this->accounts->email($event->sub);
        if ($email === null) {
            return;
        }
        $this->scope->run(WorkspaceContext::scoped('system:import', $event->workspaceId, 'owner'), function () use ($event, $email): void {
            $pending = $this->db->table('import_pending_assignees')->where('email', mb_strtolower($email));
            $taskIds = array_map(fn ($id): string => trim((string) $id), (clone $pending)->pluck('task_id')->all());
            if ($taskIds === []) {
                return;
            }
            $this->tasks->assign(WorkspaceContext::scoped('system:import', $event->workspaceId, 'owner'), $taskIds, $event->sub);
            $pending->delete();
        });
    }
}
