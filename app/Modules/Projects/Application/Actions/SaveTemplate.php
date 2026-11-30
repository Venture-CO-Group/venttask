<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Fields\Domain\Contracts\TemplateFields;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\Templates;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\Models\ProjectTemplate;
use App\Modules\Projects\Domain\Models\Section;
use App\Modules\Projects\Domain\TemplatePayload;
use App\Modules\Projects\Domain\TemplateRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.5 T6 (Figma 143:22557 + dev notes): a project — or a task with its subtasks — saved as a
 * template. What goes in: sections, tasks with dates as day offsets from the earliest date, subtasks,
 * custom fields, labels, task types, the card appearance and default view, and (optionally) the
 * descriptions. What never goes in: assignees, comments, attachments, time, followers.
 *
 * Who: anyone who sees the project (or task) saves a personal ("only me") template; a workspace
 * template is for owners and admins — and only from something every member could already see. A
 * private project's (or a task only in private projects') content stays a personal template: it is
 * never shown to people who could not see it (rule 2; decision recorded in PHASE M6.5).
 */
final class SaveTemplate
{
    /** What the "Include" checkboxes switch (tasks = sections' tasks; off keeps the sections). */
    public const INCLUDE = ['tasks', 'subtasks', 'dates', 'fields', 'card', 'descriptions'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly TemplateTaskWriter $tasks,
        private readonly TemplateFields $fields,
        private readonly AccountSettings $settings,
        private readonly AuditLog $audit,
    ) {}

    /**
     * The save dialog's counts: sections · tasks, subtasks, "day 0 … day N", and whether it may be shared.
     *
     * @return array{sections: int, tasks: int, subtasks: int, last_day: int|null, private: bool, can_share: bool}
     */
    public function summary(WorkspaceContext $context, string $projectId): array
    {
        $project = $this->visibleProject($context, $projectId);
        $payload = $this->snapshot($context, $project, array_fill_keys(self::INCLUDE, true));
        $summary = TemplatePayload::summary('project', $payload);
        $days = [];
        foreach (TemplatePayload::flatten([...array_merge(...array_column($payload['sections'], 'tasks') ?: [[]]), ...$payload['loose']]) as $node) {
            array_push($days, ...array_filter([$node['start'], $node['due']], fn ($d): bool => $d !== null));
        }

        return [
            'sections' => $summary['sections'],
            'tasks' => $summary['tasks'],
            'subtasks' => $summary['subtasks'],
            'last_day' => $days === [] ? null : max($days),
            'private' => $project->visibility === 'private',
            'can_share' => Templates::canShareWithWorkspace($context) && $project->visibility !== 'private',
        ];
    }

    /**
     * @param  array{name: string, description?: string|null, scope: string, include?: array<string, bool>}  $input
     */
    public function project(WorkspaceContext $context, string $projectId, array $input): ProjectTemplate
    {
        return $this->db->transaction(function () use ($context, $projectId, $input): ProjectTemplate {
            $project = $this->visibleProject($context, $projectId);
            $this->checkScope($context, $input['scope'], $project->visibility !== 'private');
            $include = array_merge(array_fill_keys(self::INCLUDE, true), array_intersect_key($input['include'] ?? [], array_flip(self::INCLUDE)));
            $payload = TemplatePayload::normalize('project', $this->snapshot($context, $project, $include), $context->workspaceId);

            return $this->store($context, 'project', $input, $payload, $project->color);
        });
    }

    /**
     * @param  array{name: string, description?: string|null, scope: string}  $input
     */
    public function task(WorkspaceContext $context, string $taskId, array $input): ProjectTemplate
    {
        return $this->db->transaction(function () use ($context, $taskId, $input): ProjectTemplate {
            $found = $this->tasks->task($context, $taskId) ?? throw new ResourceNotFound;
            if (! Templates::canUse($context)) {
                throw new Forbidden;
            }
            $this->checkScope($context, $input['scope'], in_array('workspace', $found['projects'], true));
            $projectId = array_key_first($found['projects']);
            $nodes = TemplatePayload::flatten([$found['node']]);
            $fields = $this->fields->snapshot($projectId === null ? null : (string) $projectId, array_column($nodes, 'id'));
            $anchor = $this->anchor($context->sub, $nodes);
            $payload = TemplatePayload::normalize('task', [
                'labels' => $fields['labels'],
                'fields' => $this->fieldsOf($fields),
                'task' => $this->node($found['node'], $fields['tasks'], $anchor, $this->zone($context->sub), array_fill_keys(self::INCLUDE, true)),
            ], $context->workspaceId);

            return $this->store($context, 'task', $input, $payload, null);
        });
    }

    private function visibleProject(WorkspaceContext $context, string $projectId): Project
    {
        $project = $this->access->roleFor($context, $projectId, ignoreArchive: true) === null ? null : Project::query()->find($projectId);
        if ($project === null) {
            throw new ResourceNotFound;
        }
        if (! Templates::canUse($context)) {
            throw new Forbidden;
        }

        return $project;
    }

    private function checkScope(WorkspaceContext $context, string $scope, bool $everyoneSeesIt): void
    {
        if ($scope !== 'workspace') {
            return;
        }
        if (! Templates::canShareWithWorkspace($context)) {
            throw new Forbidden;
        }
        if (! $everyoneSeesIt) {
            throw TemplateRefused::privateSource();
        }
    }

    /**
     * @param  array<string, bool>  $include
     * @return array<string, mixed> a raw project payload
     */
    private function snapshot(WorkspaceContext $context, Project $project, array $include): array
    {
        $trees = $include['tasks'] ? $this->tasks->project($project->id) : [];
        $all = TemplatePayload::flatten(array_merge(...array_values($trees ?: [[]])));
        $fields = $include['fields'] ? $this->fields->snapshot($project->id, array_column($all, 'id')) : ['fields' => [], 'labels' => [], 'tasks' => []];
        $anchor = $include['dates'] ? $this->anchor($context->sub, $all) : null;
        $zone = $this->zone($context->sub);
        $nodes = fn (array $list): array => array_map(fn (array $n): array => $this->node($n, $fields['tasks'], $anchor, $zone, $include), $list);

        $sections = Section::query()->where('project_id', $project->id)->orderBy('position')->orderBy('id')->get()
            ->map(fn (Section $s): array => ['name' => $s->name, 'done' => $s->is_done_column, 'wip_limit' => $s->wip_limit, 'tasks' => $nodes($trees[$s->id] ?? [])])->all();
        $payload = [
            'labels' => $fields['labels'],
            'fields' => $this->fieldsOf($fields),
            'sections' => $sections,
            'loose' => $nodes($trees[''] ?? []),
        ];
        if ($include['card']) {
            $payload['default_view'] = $project->default_view;
            $card = $project->card_defaults;
            if (is_array($card)) {
                $refOf = array_column($fields['fields'], 'ref', 'id');
                $card['fields'] = array_values(array_filter(array_map(fn ($id): ?string => is_string($id) ? ($refOf[$id] ?? null) : null, (array) ($card['fields'] ?? []))));
                $payload['card_defaults'] = $card;
            }
        }

        return $payload;
    }

    /**
     * @param  array{fields: list<array<string, mixed>>}  $fields
     * @return list<array<string, mixed>>
     */
    private function fieldsOf(array $fields): array
    {
        return array_map(fn (array $f): array => array_diff_key($f, ['id' => true]), $fields['fields']);
    }

    /**
     * @param  array<string, mixed>  $node  a read tree node
     * @param  array<string, array{labels: list<string>, values: list<array<string, mixed>>}>  $extras
     * @param  array<string, bool>  $include
     * @return array<string, mixed> a raw payload node
     */
    private function node(array $node, array $extras, ?CarbonImmutable $anchor, DateTimeZone $zone, array $include): array
    {
        $offset = fn (?string $date): ?int => $anchor === null || $date === null ? null : (int) $anchor->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone), false);
        $dueAt = $node['due_at'] === null ? null : CarbonImmutable::parse($node['due_at'])->setTimezone($zone);
        $extra = $extras[$node['id']] ?? ['labels' => [], 'values' => []];

        return [
            'title' => $node['title'],
            'type' => $include['fields'] ? $node['type'] : 'task',
            'priority' => $node['priority'],
            'description' => $include['descriptions'] ? $node['description'] : null,
            'start' => $offset($node['start_on']),
            'due' => $offset($dueAt?->toDateString() ?? $node['due_on']),
            'due_time' => $anchor !== null ? $dueAt?->format('H:i') : null,
            'estimate' => $node['estimate_minutes'],
            'labels' => $extra['labels'],
            'values' => array_map(fn (array $v): array => isset($v['date']) ? [...$v, 'date' => $offset($v['date'])] : $v, $extra['values']),
            'subtasks' => $include['subtasks'] ? array_map(fn (array $c): array => $this->node($c, $extras, $anchor, $zone, $include), $node['subtasks']) : [],
        ];
    }

    /**
     * Day 0: the earliest date in the tree (start, due, or a timed due's day in the person's zone).
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    private function anchor(string $sub, array $nodes): ?CarbonImmutable
    {
        $zone = $this->zone($sub);
        $dates = [];
        foreach ($nodes as $n) {
            array_push($dates, ...array_filter([$n['start_on'], $n['due_on'], $n['due_at'] === null ? null : CarbonImmutable::parse($n['due_at'])->setTimezone($zone)->toDateString()]));
        }

        return $dates === [] ? null : (CarbonImmutable::createFromFormat('!Y-m-d', min($dates), $zone) ?: null);
    }

    private function zone(string $sub): DateTimeZone
    {
        $zone = $this->settings->preferences($sub)['timezone'] ?? 'UTC';

        return new DateTimeZone(is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');
    }

    /**
     * @param  array{name: string, description?: string|null, scope: string}  $input
     * @param  array<string, mixed>  $payload  normalized
     */
    private function store(WorkspaceContext $context, string $kind, array $input, array $payload, ?string $color): ProjectTemplate
    {
        $summary = TemplatePayload::summary($kind, $payload);
        $description = trim((string) ($input['description'] ?? ''));
        $template = ProjectTemplate::query()->create([
            'workspace_id' => $context->workspaceId,
            'kind' => $kind,
            'scope' => $input['scope'] === 'workspace' ? 'workspace' : 'personal',
            'owner_sub' => $context->sub,
            'name' => mb_substr(trim($input['name']), 0, 120),
            'description' => $description === '' ? null : mb_substr($description, 0, 500),
            'color' => $color,
            'version' => TemplatePayload::VERSION,
            'payload' => $payload,
            'section_count' => $summary['sections'],
            'task_count' => $summary['tasks'],
            'subtask_count' => $summary['subtasks'],
            'preview' => $summary['preview'],
        ]);
        $this->audit->record('template.saved', $context->workspaceId, 'project_template', $template->id, null, [
            'kind' => $kind, 'scope' => $template->scope, 'tasks' => $summary['tasks'] + $summary['subtasks'],
        ], $context->sub);

        return $template;
    }
}
