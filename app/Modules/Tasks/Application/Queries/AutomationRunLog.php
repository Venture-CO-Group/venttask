<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.8 (ADR-0022, Figma 175:27984): a project's automation runs of the last 30 days, newest first —
 * the outcome, the rule, the depth, the action types it applied, the error code. The task's title only
 * when the viewer may see the task now (rule 2); no other content is kept. Cursor-paged.
 */
final class AutomationRunLog
{
    public const PER_PAGE = 50;

    public const FILTERS = ['all', 'failed', 'conflict', 'skipped', 'stopped'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $access,
    ) {}

    /** @return array{items: list<array<string, mixed>>, counts: array{failed: int, conflict: int}, next_cursor: string|null} */
    public function page(WorkspaceContext $viewer, string $projectId, string $filter, ?string $ruleId, ?string $cursor): array
    {
        $base = fn () => $this->db->table('automation_runs as r')->join('automation_rules as a', 'a.id', '=', 'r.rule_id')
            ->where('a.project_id', $projectId)->whereNull('a.deleted_at')->where('r.status', '<>', 'queued')
            ->when($ruleId !== null, fn ($q) => $q->where('r.rule_id', $ruleId));
        $rows = $base()
            ->when($filter !== 'all', fn ($q) => $q->where('r.status', $filter))
            ->when(is_string($cursor) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $cursor) === 1, fn ($q) => $q->where('r.id', '<', $cursor))
            ->orderByDesc('r.id')->limit(self::PER_PAGE + 1)
            ->get(['r.id', 'r.rule_id', 'a.name as rule_name', 'r.task_id', 'r.status', 'r.error_code', 'r.depth', 'r.actions', 'r.created_at', 'r.finished_at'])
            ->all();
        $more = count($rows) > self::PER_PAGE;
        $rows = array_slice($rows, 0, self::PER_PAGE);
        $taskIds = array_values(array_unique(array_filter(array_map(fn (object $r): ?string => $r->task_id === null ? null : trim((string) $r->task_id), $rows))));
        $visible = array_flip($this->access->visibleIds($viewer, $taskIds));
        $titles = $visible === [] ? [] : $this->db->table('tasks')->whereIn('id', array_keys($visible))->pluck('title', 'id')->mapWithKeys(fn ($t, $id): array => [trim((string) $id) => (string) $t])->all();
        $counts = $base()->whereIn('r.status', ['failed', 'conflict'])->groupBy('r.status')->selectRaw('r.status, count(*) as n')->pluck('n', 'status');

        return [
            'items' => array_map(function (object $r) use ($titles): array {
                $task = $r->task_id === null ? null : trim((string) $r->task_id);

                return [
                    'id' => (string) $r->id,
                    'rule' => ['id' => (string) $r->rule_id, 'name' => (string) $r->rule_name],
                    'task' => $task !== null && isset($titles[$task]) ? ['id' => $task, 'title' => $titles[$task]] : null,
                    'status' => (string) $r->status,
                    'error_code' => $r->error_code === null ? null : (string) $r->error_code,
                    'depth' => (int) $r->depth,
                    'actions' => $r->actions === null ? [] : array_values((array) json_decode((string) $r->actions, true)),
                    'created_at' => CarbonImmutable::parse((string) $r->created_at)->utc()->toIso8601ZuluString(),
                ];
            }, $rows),
            'counts' => ['failed' => (int) ($counts['failed'] ?? 0), 'conflict' => (int) ($counts['conflict'] ?? 0)],
            'next_cursor' => $more && $rows !== [] ? (string) end($rows)->id : null,
        ];
    }
}
