<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Fields\Application\Queries\Labels;
use App\Modules\Fields\Application\Queries\TaskExtras;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.8 (ADR-0022, Figma 175:27535): a project's automation rules as the list and the editor show
 * them — the JSON triple, the switch, the automatic pause and why, who it runs as, the runs of the
 * last 24 hours — and the catalogue the editor picks from (the project's sections, the workspace's
 * labels, the people who can be assigned, the project's custom fields). Visibility is the caller's
 * check (ManageAutomations::view).
 */
final class AutomationRules
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
        private readonly ProjectSections $sections,
        private readonly Labels $labels,
        private readonly TaskExtras $fields,
    ) {}

    /** @return list<array<string, mixed>> */
    public function ofProject(string $projectId): array
    {
        $rows = $this->db->table('automation_rules')->where('project_id', $projectId)->whereNull('deleted_at')->orderBy('id')->get();

        return $this->shape($rows->all());
    }

    /** @return array<string, mixed>|null */
    public function one(string $ruleId): ?array
    {
        $row = $this->db->table('automation_rules')->where('id', $ruleId)->whereNull('deleted_at')->first();

        return $row === null ? null : $this->shape([$row])[0];
    }

    /**
     * What the editor offers. People: whoever can be assigned there (managers only — $assignable) plus
     * everyone the rules already name, by name.
     *
     * @param  list<string>  $assignable
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, mixed>
     */
    public function catalogue(WorkspaceContext $context, string $projectId, array $assignable, array $rules): array
    {
        $named = [];
        foreach ($rules as $rule) {
            foreach ([...(array) $rule['conditions'], ...(array) $rule['actions']] as $item) {
                foreach (['value', 'sub', 'to'] as $key) {
                    if (is_string($item[$key] ?? null) && (($item['field'] ?? null) === 'assignee' || $key !== 'value')) {
                        $named[] = $item[$key];
                    }
                }
            }
        }
        $subs = array_values(array_unique([...$assignable, ...$named]));
        $names = $this->names->of($subs);

        return [
            'sections' => array_map(fn (array $s): array => ['id' => $s['id'], 'name' => $s['name'], 'is_done_column' => $s['is_done_column']], $this->sections->ofProject($projectId)),
            'labels' => array_map(fn (array $l): array => ['id' => $l['id'], 'name' => $l['name'], 'color' => $l['color']], $this->labels->for($context)),
            'people' => array_map(fn (string $sub): array => ['sub' => $sub, 'name' => $names[$sub] ?? '', 'assignable' => in_array($sub, $assignable, true)], $subs),
            'fields' => array_map(fn (array $f): array => ['id' => (string) $f['id'], 'name' => (string) $f['name'], 'type' => (string) $f['type'], 'options' => array_values((array) ($f['options'] ?? []))], $this->fields->fieldsOf($projectId)),
        ];
    }

    /**
     * @param  array<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    private function shape(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn (object $r): string => (string) $r->id, $rows);
        // One query for every rule's runs of the last 24 hours (the list's badge).
        $runs = $this->db->table('automation_runs')->whereIn('rule_id', $ids)->where('created_at', '>=', now()->subDay())
            ->whereIn('status', ['success', 'conflict', 'failed'])->groupBy('rule_id')->selectRaw('rule_id, count(*) as n')->pluck('n', 'rule_id');
        $creators = array_values(array_unique(array_filter(array_map(fn (object $r): ?string => is_string($r->created_by) ? $r->created_by : null, $rows))));
        $names = $this->names->of($creators);

        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->row($r, $names, $runs->all());
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $names
     * @param  array<array-key, mixed>  $runs
     * @return array<string, mixed>
     */
    private function row(object $r, array $names, array $runs): array
    {
        return [
            'id' => (string) $r->id,
            'project_id' => trim((string) $r->project_id),
            'name' => (string) $r->name,
            'enabled' => (bool) $r->enabled,
            'trigger' => json_decode((string) $r->trigger, true),
            'conditions' => json_decode((string) $r->conditions, true),
            'actions' => json_decode((string) $r->actions, true),
            'schema_version' => (int) $r->schema_version,
            'status' => $r->paused_reason !== null ? 'paused' : ((bool) $r->enabled ? 'active' : 'off'),
            'paused_reason' => $r->paused_reason,
            'paused_at' => $r->paused_at === null ? null : (new \DateTimeImmutable((string) $r->paused_at))->format(DATE_ATOM),
            'created_by' => is_string($r->created_by) ? ['sub' => $r->created_by, 'name' => $names[$r->created_by] ?? ''] : null,
            'runs_24h' => (int) ($runs[(string) $r->id] ?? 0),
            'version' => (int) $r->version,
            'updated_at' => (new \DateTimeImmutable((string) $r->updated_at))->format(DATE_ATOM),
        ];
    }
}
