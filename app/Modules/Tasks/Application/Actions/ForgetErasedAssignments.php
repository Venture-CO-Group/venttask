<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * M6.13 (H19, owner 2026-12-01 "every personal reference empty"): an erased account follows no task,
 * open work is no longer theirs (unassigned; the version moves on, so an open editor sees the
 * change — rule 7), and no form hands new submissions to them. A completed task keeps its history:
 * its assignee shows as "Deleted user" (spec 18) — HUMAN-QUEUE H71 records this reading.
 *
 * Review B2: the unassignment is a task write like any other — per workspace inside its scope,
 * audited (`task.unassigned`, actor system:erasure, reason account_erased) and announced through
 * the outbox (search index, dashboard cache, realtime). The erased person is told nothing.
 *
 * M7.2a (ADR-0027): on an open task with several assignees only their row goes; the others close
 * up and, if they were the primary, the next one steps up.
 */
final class ForgetErasedAssignments
{
    public const ACTOR = 'system:erasure';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly TaskAssignees $assignees,
    ) {}

    public function handle(AccountErased $event): void
    {
        $sub = $event->sub;
        $owner = DB::connection('pgsql_owner');
        $owner->table('task_followers')->where('sub', $sub)->delete();

        // Which workspaces hold their forms and open work: a cross-workspace look (owner); the writes run scoped.
        $formWorkspaces = $owner->table('forms')->where('assignee_sub', $sub)
            ->distinct()->pluck('workspace_id')->map(fn ($id): string => trim((string) $id))->all();
        foreach ($formWorkspaces as $workspaceId) {
            // Re-review nit: a form's new submissions no longer go to them — audited like the tasks.
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($workspaceId, $sub): void {
                $ids = $this->db->table('forms')->where('assignee_sub', $sub)->orderBy('id')->lockForUpdate()
                    ->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
                foreach ($ids as $formId) {
                    $this->db->table('forms')->where('id', $formId)->update(['assignee_sub' => null, 'updated_at' => now()]);
                    $this->audit->record('form.assignee_cleared', $workspaceId, 'form', $formId,
                        ['assignee_sub' => $sub], ['assignee_sub' => null, 'reason' => 'account_erased'], self::ACTOR);
                }
            });
        }

        $open = fn (ConnectionInterface $db) => $db->table('tasks')->whereNull('completed_at')
            ->where(fn ($q) => $q->where('assignee_sub', $sub)
                ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('task_assignees as ta')->whereColumn('ta.task_id', 'tasks.id')->where('ta.sub', $sub)));
        $workspaces = $open($owner)->distinct()->pluck('workspace_id')->map(fn ($id): string => trim((string) $id))->all();
        foreach ($workspaces as $workspaceId) {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($workspaceId, $sub, $open): void {
                $ids = $open($this->db)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
                foreach ($ids as $taskId) {
                    $before = array_map('strval', $this->db->table('task_assignees')->where('task_id', $taskId)->orderBy('position')->pluck('sub')->all());
                    $after = array_values(array_filter($before, fn (string $s): bool => $s !== $sub));
                    $this->assignees->putRow($workspaceId, $taskId, $after);
                    $this->audit->record('task.unassigned', $workspaceId, 'task', $taskId,
                        ['assignee_sub' => $before[0] ?? $sub, 'assignees' => $before === [] ? [$sub] : $before],
                        ['assignee_sub' => $after[0] ?? null, 'assignees' => $after, 'reason' => 'account_erased'], self::ACTOR);
                    // No former subs: nobody is notified about it — least of all the erased account.
                    $this->outbox->record(new TaskChanged('updated', $workspaceId, $taskId, self::ACTOR, '', [], [], ['assignee_sub', 'assignees'], ['assignee_sub' => $after[0] ?? null, 'assignees' => $after, 'assignees_added' => []]));
                }
            });
        }
    }
}
