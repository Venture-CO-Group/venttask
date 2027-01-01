<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Tasks\Application\Actions\TaskAssignees;
use App\Modules\Tasks\Domain\Contracts\TaskImports;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * The import's task writer. Lists are locked once per run and their last key kept, so ten
 * thousand tasks do not mean ten thousand "last position" queries (spec 11: 10 000 tasks ≤ 5 min).
 */
final class DatabaseTaskImports implements TaskImports
{
    /** @var array<string, string|null> list key → last position given out in this run */
    private array $last = [];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ActivityLog $activities,
        private readonly AuditLog $audit,
        private readonly TaskAssignees $assignees,
    ) {}

    public function write(WorkspaceContext $context, array $task): array
    {
        [$description, $text] = $this->description($task['notes']);
        $dueAt = $task['due_at'];
        $values = [
            'title' => mb_substr(trim($task['title']) !== '' ? trim($task['title']) : '—', 0, 500),
            'description' => $description === null ? null : json_encode($description, JSON_THROW_ON_ERROR),
            'description_text' => $text,
            'assignee_sub' => $task['assignee_sub'],
            'start_on' => $task['start_on'],
            'due_on' => $dueAt === null ? $task['due_on'] : null, // one of the two (spec 8.1)
            'due_at' => $dueAt,
            'completed_at' => $task['completed_at'],
            'completed_by' => $task['completed_at'] === null ? null : $context->sub,
            'type' => $type = in_array($task['type'] ?? 'task', ['task', 'milestone', 'approval'], true) ? (string) ($task['type'] ?? 'task') : 'task',
            'approval_status' => $type === 'approval' ? ($task['approval_status'] ?? 'pending') : null,
        ];
        // M6.4 T5: the source's estimate, when it has one (an estimate typed here is not cleared by a re-run without).
        if (isset($task['estimate_minutes'])) {
            $values['estimate_minutes'] = max(0, min(100000, (int) $task['estimate_minutes']));
        }
        // T4: a backwards range from a source (a CSV) keeps the due date and drops the start.
        if ($values['start_on'] !== null && $values['due_on'] !== null && $values['start_on'] > $values['due_on']) {
            $values['start_on'] = null;
        }

        if ($task['id'] !== null) {
            $current = $this->db->table('tasks')->where('id', $task['id'])->first();
            if ($current !== null && $current->deleted_at === null) {
                // Done before, done now: when it was done is not news (a CSV has only the day, "keep dates" off has now).
                if ($current->completed_at !== null && $values['completed_at'] !== null) {
                    $values['completed_at'] = (string) $current->completed_at;
                    $values['completed_by'] = $current->completed_by;
                }
                // The source's first assignee is the primary, its others are added; who was added here stays (ADR-0027).
                $was = $this->assignees->listOf((string) $task['id']);
                if ($values['assignee_sub'] === null && ($task['keep_assignees'] ?? false)) {
                    $values['assignee_sub'] = $current->assignee_sub; // the source names nobody we know: whoever is on it here stays
                }
                $list = $current->assignee_sub === $values['assignee_sub'] ? $was : TaskAssignees::withPrimary($was, $values['assignee_sub']);
                $list = array_slice(array_values(array_unique([...$list, ...($task['co_assignees'] ?? [])])), 0, TaskAssignees::MAX);
                $changed = $list !== $was || $this->differs($current, $values);
                if ($changed) {
                    $this->db->table('tasks')->where('id', $task['id'])->update([...array_diff_key($values, array_flip(['assignee_sub'])), 'version' => $this->db->raw('version + 1'), 'updated_at' => now()]);
                    if ($list !== $was) {
                        $this->assignees->putRow((string) $context->workspaceId, (string) $task['id'], $list, false);
                    }
                }

                return ['id' => (string) $task['id'], 'changed' => $changed, 'version' => (int) $current->version + ($changed ? 1 : 0)];
            }
        }

        $id = (string) Str::ulid();
        $parent = $task['parent_id'] === null ? null : $this->db->table('tasks')->where('id', $task['parent_id'])->first(['id', 'root_id']);
        $this->db->table('tasks')->insert([
            ...$values,
            'id' => $id,
            'workspace_id' => $context->workspaceId,
            'parent_id' => $parent?->id,
            'root_id' => $parent === null ? $id : $parent->root_id,
            'priority' => 'none',
            'position' => $parent === null
                ? $this->next('private:'.$context->sub, fn () => $this->db->table('tasks')->whereNull('parent_id')->where('created_by', $context->sub)->max('position'))
                : $this->next('subtasks:'.$parent->id, fn () => $this->db->table('tasks')->where('parent_id', $parent->id)->max('position')),
            'created_by' => $context->sub,
            'version' => 1,
            'created_at' => $task['created_at'] ?? now(),
            'updated_at' => now(),
        ]);
        $this->assignees->seed((string) $context->workspaceId, [$id => $values['assignee_sub'] === null ? [] : [$values['assignee_sub'], ...($task['co_assignees'] ?? [])]]);
        if ($parent === null) {
            $this->addToProject($context, $id, $task['project_id'], $task['section_id']);
        }
        $this->activities->record($context, $id, 'imported', null, ['source' => $task['source']]); // the one row an imported task gets (spec 11.4)

        return ['id' => $id, 'changed' => true, 'version' => 1];
    }

    public function logTime(WorkspaceContext $context, string $taskId, string $sub, int $minutes, string $spentOn, ?string $note = null): string
    {
        $id = (string) Str::ulid();
        $this->db->table('time_entries')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'sub' => $sub, 'source' => 'import',
            'spent_on' => $spentOn, 'minutes' => max(0, min(100000, $minutes)), 'note' => $note === null ? null : mb_substr($note, 0, 500), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function forgetTime(WorkspaceContext $context, array $entryIds): int
    {
        return $entryIds === [] ? 0 : $this->db->table('time_entries')->whereIn('id', $entryIds)->where('source', 'import')->delete();
    }

    public function addToProject(WorkspaceContext $context, string $taskId, string $projectId, ?string $sectionId): ?string
    {
        if ($this->db->table('project_tasks')->where('project_id', $projectId)->where('task_id', $taskId)->exists()) {
            return null;
        }
        $row = (string) Str::ulid();
        $this->db->table('project_tasks')->insert([
            'id' => $row, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'task_id' => $taskId, 'section_id' => $sectionId,
            'position' => $this->next('project:'.$projectId.':'.($sectionId ?? '-'), fn () => $this->db->table('project_tasks')->where('project_id', $projectId)->where('section_id', $sectionId)->max('position'), 'project:'.$projectId),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $row;
    }

    public function unlink(WorkspaceContext $context, array $rowIds): void
    {
        foreach (array_chunk($rowIds, 1000) as $chunk) {
            $this->db->table('project_tasks')->whereIn('id', $chunk)->delete();
        }
    }

    public function waitOn(WorkspaceContext $context, string $taskId, array $blockerIds): void
    {
        foreach (array_unique($blockerIds) as $blocker) {
            if ($blocker === $taskId) {
                continue;
            }
            $this->db->table('task_dependencies')->insertOrIgnore([
                'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'blocker_id' => $blocker, 'created_by' => $context->sub, 'created_at' => now(),
            ]);
        }
    }

    public function assign(WorkspaceContext $context, array $taskIds, string $sub): int
    {
        $count = 0;
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            $open = $this->db->table('tasks')->whereIn('id', $chunk)->whereNull('assignee_sub')->whereNull('deleted_at')->pluck('id');
            foreach ($open as $id) {
                $this->assignees->putRow((string) $context->workspaceId, trim((string) $id), [$sub]);
                $count++;
            }
        }

        return $count;
    }

    public function addAssignee(WorkspaceContext $context, array $taskIds, string $sub): int
    {
        $count = 0;
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            foreach ($this->db->table('tasks')->whereIn('id', $chunk)->whereNull('deleted_at')->lockForUpdate()->pluck('id') as $id) {
                $list = $this->assignees->listOf(trim((string) $id));
                if (! in_array($sub, $list, true) && count($list) < TaskAssignees::MAX) {
                    $this->assignees->putRow((string) $context->workspaceId, trim((string) $id), [...$list, $sub]);
                    $count++;
                }
            }
        }

        return $count;
    }

    public function versions(array $taskIds): array
    {
        $out = [];
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            foreach ($this->db->table('tasks')->whereIn('id', $chunk)->whereNull('deleted_at')->get(['id', 'version']) as $row) {
                $out[trim((string) $row->id)] = (int) $row->version;
            }
        }

        return $out;
    }

    public function trash(WorkspaceContext $context, array $taskIds, string $batch): int
    {
        $count = 0;
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            $count += $this->db->table('tasks')->whereIn('id', $chunk)->whereNull('deleted_at')
                ->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'deleted_batch' => $batch, 'version' => $this->db->raw('version + 1'), 'updated_at' => now()]);
        }
        $this->audit->record('tasks.deleted', $context->workspaceId, 'task_batch', $batch, null, ['tasks' => $count, 'via' => 'import_undo'], $context->sub);

        return $count;
    }

    /** The next key at the end of a list: the list is locked the first time, its end read once. */
    private function next(string $list, \Closure $max, ?string $lock = null): string
    {
        if (! array_key_exists($list, $this->last)) {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:list:'.($lock ?? $list)]);
            $found = $max();
            $this->last[$list] = $found === null ? null : (string) $found;
        }

        return $this->last[$list] = FractionalIndex::between($this->last[$list], null);
    }

    /**
     * Plain text from the source as a description: one paragraph per line, on the allowlist.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function description(string $notes): array
    {
        $lines = array_values(array_filter(array_map('rtrim', preg_split('/\R/u', mb_substr($notes, 0, 20000)) ?: []), fn (string $l): bool => trim($l) !== ''));
        if ($lines === []) {
            return [null, null];
        }

        try {
            $clean = RichText::clean(['type' => 'doc', 'content' => array_map(fn (string $line): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]], $lines)]);

            return [$clean->document, $clean->text];
        } catch (InvalidRichText) {
            return [null, null];
        }
    }

    /** @param  array<string, mixed>  $values */
    private function differs(object $current, array $values): bool
    {
        foreach ($values as $column => $value) {
            $was = $current->{$column} ?? null;
            if ($column === 'description') {
                continue; // its text (description_text) is compared; the stored JSON's key order is the database's
            } elseif (in_array($column, ['due_at', 'completed_at'], true)) {
                $was = $was === null ? null : strtotime((string) $was);
                $value = $value === null ? null : strtotime((string) $value);
            } elseif ($column === 'completed_by') {
                continue; // who completed it is ours; the time is the source's
            }
            if ((string) $was !== (string) $value) {
                return true;
            }
        }

        return false;
    }
}
