<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\Events\MyDayChanged;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Today's order in My Day, as the person sees it (UI/UX 5.1): the whole open Today list, across
 * workspaces, in one call. Every task in it gets a my_day entry for today with a position in that
 * order — a task due today that was never planned, or one carried over, simply becomes planned.
 * Runs in the personal scope; each task must be visible to the person in its own workspace.
 */
final class OrderMyDay
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly MyDay $day,
        private readonly UserClock $clock,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  list<array{id: string, slug: string, name: string, role: string}>  $memberships
     * @param  list<string>  $taskIds  the open Today list, top to bottom
     */
    public function handle(WorkspaceContext $context, array $memberships, array $taskIds): void
    {
        $taskIds = array_values(array_unique($taskIds));
        $workspaceOf = $this->day->visibleWorkspaces($context->sub, $memberships, $taskIds);
        if (count($workspaceOf) !== count($taskIds)) {
            throw new ResourceNotFound;
        }

        $today = $this->clock->today($context->sub)->format('Y-m-d');
        $this->db->transaction(function () use ($context, $taskIds, $workspaceOf, $today): void {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:list:my-day:'.$context->sub]);
            $position = null;
            $byWorkspace = [];
            foreach ($taskIds as $taskId) {
                $position = FractionalIndex::between($position, null);
                $this->db->statement(
                    'insert into my_day_entries (id, workspace_id, task_id, sub, my_day_date, position, created_at, updated_at)
                     values (?, ?, ?, ?, ?, ?, now(), now())
                     on conflict (task_id, sub) do update set my_day_date = excluded.my_day_date, position = excluded.position, updated_at = now()',
                    [(string) Str::ulid(), $workspaceOf[$taskId], $taskId, $context->sub, $today, $position],
                );
                $byWorkspace[$workspaceOf[$taskId]][] = $taskId;
            }
            foreach ($byWorkspace as $workspaceId => $ids) {
                $this->audit->record('task.my_day_ordered', $workspaceId, 'task', $ids[0], null, ['date' => $today, 'task_ids' => $ids], $context->sub);
            }
            $this->outbox->record(new MyDayChanged('ordered', $context->sub, (string) array_key_first($byWorkspace)));
        });
    }
}
