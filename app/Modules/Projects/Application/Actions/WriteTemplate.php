<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Fields\Domain\Contracts\TemplateFields;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\Models\Section;
use App\Modules\Projects\Domain\TemplatePayload;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * M6.5 T6: writes a normalized template payload — the one path for a saved template, a built-in
 * starter and the onboarding's first project. Runs inside the caller's transaction. Day offsets
 * become dates from the anchor (the chosen start date, or today); a timed due date keeps its time
 * of day in the person's time zone.
 */
final class WriteTemplate
{
    public function __construct(
        private readonly TemplateTaskWriter $tasks,
        private readonly TemplateFields $fields,
        private readonly AccountSettings $settings,
    ) {}

    /**
     * Sections, tasks, fields, labels and the card appearance into a (new) project.
     *
     * @param  array<string, mixed>  $payload  normalized project payload
     * @return array{tasks: list<string>, labels: list<string>}
     */
    public function project(WorkspaceContext $context, Project $project, array $payload, string $anchor): array
    {
        $bySection = [];
        $position = Section::query()->where('project_id', $project->id)->max('position');
        foreach ($payload['sections'] as $section) {
            $position = FractionalIndex::between($position === null ? null : (string) $position, null);
            $row = Section::query()->create([
                'workspace_id' => $context->workspaceId,
                'project_id' => $project->id,
                'name' => $section['name'],
                'position' => $position,
                'is_done_column' => $section['done'],
                'wip_limit' => $section['wip_limit'],
            ]);
            $bySection[$row->id] = $section['tasks'];
        }
        if ($payload['loose'] !== []) {
            $bySection[''] = $payload['loose'];
        }

        $written = $this->tasks($context, $project->id, $bySection, $payload, $anchor, createFields: true, atTop: false);

        $changes = [];
        if (isset($payload['default_view'])) {
            $changes['default_view'] = $payload['default_view'];
        }
        if (isset($payload['card_defaults'])) {
            $card = $payload['card_defaults'];
            if (isset($card['fields'])) {
                $card['fields'] = array_values(array_filter(array_map(fn (string $ref): ?string => $written['fields'][$ref] ?? null, $card['fields'])));
            }
            $changes['card_defaults'] = $card;
        }
        if ($changes !== []) {
            $project->fill($changes)->save();
        }

        return ['tasks' => $written['tasks'], 'labels' => $written['labels']];
    }

    /**
     * A task template: the task (and its subtasks) at the top of a section of an existing project.
     * Fields the project does not have are left out — applying a task never defines fields.
     *
     * @param  array<string, mixed>  $payload  normalized task payload
     * @return array{tasks: list<string>, labels: list<string>}
     */
    public function task(WorkspaceContext $context, string $projectId, ?string $sectionId, array $payload, string $anchor): array
    {
        $written = $this->tasks($context, $projectId, [$sectionId ?? '' => [$payload['task']]], $payload, $anchor, createFields: false, atTop: true);

        return ['tasks' => $written['tasks'], 'labels' => $written['labels']];
    }

    /** "Today" in the person's time zone, as Y-m-d — the anchor when none is chosen. */
    public function today(string $sub): string
    {
        return CarbonImmutable::now($this->zone($sub))->toDateString();
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $bySection
     * @param  array<string, mixed>  $payload
     * @return array{tasks: list<string>, labels: list<string>, fields: array<string, string>}
     */
    private function tasks(WorkspaceContext $context, string $projectId, array $bySection, array $payload, string $anchor, bool $createFields, bool $atTop): array
    {
        $zone = $this->zone($context->sub);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $anchor, $zone) ?: CarbonImmutable::now($zone)->startOfDay();
        $resolved = array_map(fn (array $nodes): array => array_map(fn (array $n): array => $this->resolve($n, $start), $nodes), $bySection);
        $ids = $bySection === [] ? [] : $this->tasks->write($context, $projectId, $resolved, $atTop);

        $assignments = [];
        $flat = TemplatePayload::flatten(array_merge(...array_values($bySection ?: [[]])));
        foreach ($flat as $i => $node) {
            if (! isset($ids[$i]) || ($node['labels'] === [] && $node['values'] === [])) {
                continue;
            }
            $assignments[$ids[$i]] = [
                'labels' => $node['labels'],
                'values' => array_map(fn (array $v): array => isset($v['date']) ? [...$v, 'date' => $start->addDays($v['date'])->toDateString()] : $v, $node['values']),
            ];
        }
        $fields = ['labels' => [], 'fields' => []];
        if ($assignments !== [] || ($createFields && $payload['fields'] !== [])) {
            $fields = $this->fields->apply($context, $projectId, $payload['fields'], $payload['labels'], $assignments, $createFields);
        }

        return ['tasks' => $ids, 'labels' => $fields['labels'], 'fields' => $fields['fields']];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function resolve(array $node, CarbonImmutable $start): array
    {
        $due = $node['due'] === null ? null : $start->addDays($node['due']);

        return [
            'title' => $node['title'],
            'type' => $node['type'],
            'priority' => $node['priority'],
            'description' => $node['description'],
            'start_on' => $node['start'] === null ? null : $start->addDays($node['start'])->toDateString(),
            'due_on' => $due?->toDateString(),
            'due_at' => $due !== null && $node['due_time'] !== null
                ? CarbonImmutable::createFromFormat('Y-m-d H:i', $due->toDateString().' '.$node['due_time'], $start->getTimezone())?->utc()->toIso8601ZuluString()
                : null,
            'estimate_minutes' => $node['estimate'],
            'assignee_sub' => $node['assignee'] ?? null,
            'subtasks' => array_map(fn (array $c): array => $this->resolve($c, $start), $node['subtasks']),
        ];
    }

    private function zone(string $sub): DateTimeZone
    {
        $zone = $this->settings->preferences($sub)['timezone'] ?? 'UTC';

        return new DateTimeZone(is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');
    }
}
