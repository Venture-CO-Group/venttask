<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\SpreadsheetCell;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.4 T5 (dev note 2): the time entries as CSV — a project's, everyone's, for its project admin;
 * otherwise the person's own in the workspace (on the tasks they still see). Times in the
 * exporter's time zone; every cell formula-safe (M5.6 S7). Only finished entries count.
 */
final class TimeExport
{
    public const HEADER = ['Date', 'Start', 'End', 'Minutes', 'Hours', 'Person', 'Task', 'Project', 'Note', 'Source', 'Entry ID', 'Task ID'];

    private const MAX_ROWS = 50000;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $access,
        private readonly ProjectAccess $projects,
        private readonly ProfileNames $people,
        private readonly UserClock $clock,
    ) {}

    /** @return array{name: string, csv: string} */
    public function handle(WorkspaceContext $context, ?string $projectId, ?string $from, ?string $to): array
    {
        $query = $this->db->table('time_entries as e')->join('tasks as t', 't.id', '=', 'e.task_id')
            ->whereNotNull('e.minutes')->whereNull('t.deleted_at');
        $name = 'time';
        if ($projectId !== null) {
            $role = $this->projects->roleFor($context, $projectId) ?? throw new ResourceNotFound;
            if ($role !== ProjectRole::Admin) {
                throw new Forbidden; // spec 23.4: the project admin reads everyone's time
            }
            $query->whereIn('t.root_id', fn ($q) => $q->select('task_id')->from('project_tasks')->where('project_id', $projectId));
            $name = (string) ($this->db->table('projects')->where('id', $projectId)->value('name') ?? 'time');
        } else {
            [$visible, $bindings] = $this->access->visibleSql($context, 't');
            $query->where('e.sub', $context->sub)->whereRaw($visible, $bindings);
        }
        if ($from !== null) {
            $query->where('e.spent_on', '>=', $from);
        }
        if ($to !== null) {
            $query->where('e.spent_on', '<=', $to);
        }
        $rows = $query->orderBy('e.spent_on')->orderByRaw('e.started_at nulls first')->orderBy('e.id')->limit(self::MAX_ROWS)
            ->get(['e.id', 'e.task_id', 'e.sub', 'e.source', 'e.spent_on', 'e.started_at', 'e.ended_at', 'e.minutes', 'e.note', 't.title', 't.root_id'])->all();

        $people = $this->people->of(array_values(array_unique(array_map(fn (object $r): string => (string) $r->sub, $rows))));
        $projectNames = $this->projectNames(array_values(array_unique(array_map(fn (object $r): string => trim((string) $r->root_id), $rows))));
        $zone = $this->clock->timeZone($context->sub);
        $local = fn (mixed $v): string => $v === null ? '' : CarbonImmutable::parse((string) $v)->setTimezone($zone)->format('Y-m-d H:i');

        $csv = SpreadsheetCell::csv(self::HEADER, array_map(fn (object $r): array => [
            substr((string) $r->spent_on, 0, 10), $local($r->started_at), $local($r->ended_at), (int) $r->minutes,
            number_format((int) $r->minutes / 60, 2, '.', ''), $people[(string) $r->sub] ?? '', (string) $r->title,
            $projectNames[trim((string) $r->root_id)] ?? '', (string) ($r->note ?? ''), (string) $r->source, trim((string) $r->id), trim((string) $r->task_id),
        ], $rows));

        return ['name' => $name, 'csv' => $csv];
    }

    /**
     * @param  list<string>  $rootIds
     * @return array<string, string> root task → its projects' names
     */
    private function projectNames(array $rootIds): array
    {
        if ($rootIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->table('project_tasks as pt')->join('projects as p', 'p.id', '=', 'pt.project_id')
            ->whereIn('pt.task_id', $rootIds)->orderBy('p.name')->get(['pt.task_id', 'p.name']) as $r) {
            $key = trim((string) $r->task_id);
            $out[$key] = isset($out[$key]) ? $out[$key].', '.$r->name : (string) $r->name;
        }

        return $out;
    }
}
