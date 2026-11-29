<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskReminderView;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;

/**
 * spec 23.2 T8 (Figma 138:19620): a person's own reminders on a task they can see — several per
 * task, the moment in UTC, pending / done / dismissed. Nobody else's reminder exists for them
 * (404). Deleting one has an Undo (rule 4).
 */
final class ManageReminders implements Undoable
{
    /** At most this many reminders of one person on one task. */
    public const MAX_PER_TASK = 20;

    public function __construct(
        private readonly TaskWrites $writes,
        private readonly UndoTokens $undo,
    ) {}

    /** @return list<array{id: string, task_id: string, remind_at: string, state: string, auto: bool}> */
    public function list(WorkspaceContext $context, string $taskId): array
    {
        $this->visible($context, $taskId);

        return array_map(fn (object $r): array => TaskReminderView::of($r), $this->writes->db->table('task_reminders')
            ->where('task_id', $taskId)->where('sub', $context->sub)->where('state', 'pending')->orderBy('remind_at')->get()->all());
    }

    /** @return array{id: string, task_id: string, remind_at: string, state: string, auto: bool} */
    public function create(WorkspaceContext $context, string $taskId, DateTimeInterface $at): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $at): array {
            $this->visible($context, $taskId);
            $utc = CarbonImmutable::instance($at)->utc();
            if ($utc->lessThanOrEqualTo(CarbonImmutable::now())) {
                throw TaskRules::reminderInPast();
            }
            $count = $this->writes->db->table('task_reminders')->where('task_id', $taskId)->where('sub', $context->sub)->where('state', 'pending')->count();
            if ($count >= self::MAX_PER_TASK) {
                throw TaskRules::tooManyReminders();
            }
            $id = (string) Str::ulid();
            $this->writes->db->table('task_reminders')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'sub' => $context->sub,
                'remind_at' => $utc, 'state' => 'pending', 'auto' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->view($id);
        });
    }

    /**
     * @param  array{state?: string, remind_at?: DateTimeInterface}  $changes
     * @return array{id: string, task_id: string, remind_at: string, state: string, auto: bool}
     */
    public function update(WorkspaceContext $context, string $taskId, string $reminderId, array $changes): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $reminderId, $changes): array {
            $this->own($context, $taskId, $reminderId);
            $set = ['updated_at' => now()];
            if (isset($changes['state'])) {
                $set['state'] = $changes['state'];
            }
            if (isset($changes['remind_at'])) {
                $utc = CarbonImmutable::instance($changes['remind_at'])->utc();
                if ($utc->lessThanOrEqualTo(CarbonImmutable::now())) {
                    throw TaskRules::reminderInPast();
                }
                // A new moment ("snooze") is told again.
                $set += ['remind_at' => $utc, 'notified_at' => null, 'state' => $changes['state'] ?? 'pending'];
            }
            $this->writes->db->table('task_reminders')->where('id', $reminderId)->update($set);

            return $this->view($reminderId);
        });
    }

    public function delete(WorkspaceContext $context, string $taskId, string $reminderId): IssuedUndo
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $reminderId): IssuedUndo {
            $row = $this->own($context, $taskId, $reminderId);
            $this->writes->db->table('task_reminders')->where('id', $reminderId)->delete();

            return $this->undo->issue(self::class, ['row' => (array) $row]);
        });
    }

    /** The Undo of delete: the same reminder back, as it was. */
    public function undo(array $payload, WorkspaceContext $context): void
    {
        /** @var array<string, mixed> $row */
        $row = $payload['row'];
        if ((string) $row['sub'] !== $context->sub) {
            throw new ResourceNotFound;
        }
        $this->visible($context, trim((string) $row['task_id']));
        $this->writes->db->table('task_reminders')->insertOrIgnore([...$row, 'id' => trim((string) $row['id']), 'task_id' => trim((string) $row['task_id']), 'workspace_id' => $context->workspaceId]);
    }

    private function visible(WorkspaceContext $context, string $taskId): void
    {
        if ($this->writes->access->roleForId($context, $taskId) === null) {
            throw new ResourceNotFound;
        }
    }

    private function own(WorkspaceContext $context, string $taskId, string $reminderId): object
    {
        $this->visible($context, $taskId);
        $row = $this->writes->db->table('task_reminders')->where('id', $reminderId)->where('task_id', $taskId)->where('sub', $context->sub)->lockForUpdate()->first();

        return $row ?? throw new ResourceNotFound;
    }

    /** @return array{id: string, task_id: string, remind_at: string, state: string, auto: bool} */
    private function view(string $id): array
    {
        return TaskReminderView::of($this->writes->db->table('task_reminders')->where('id', $id)->first() ?? throw new ResourceNotFound);
    }
}
