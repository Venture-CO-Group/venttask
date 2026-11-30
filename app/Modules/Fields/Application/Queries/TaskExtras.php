<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Queries;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Fields\Domain\FieldType;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskIds;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * Labels and custom fields beside the tasks (spec 7.2, 8.3): a project's field definitions with
 * every task's values and labels (list, board, filters), or one task's (the panel). Only for what
 * the person may see (404 otherwise).
 */
final class TaskExtras
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly TaskAccess $tasks,
        private readonly TaskIds $taskIds,
        private readonly Billing $billing,
    ) {}

    /** @return array{fields: list<array<string, mixed>>, values: array<string, array<string, mixed>>, labels: array<string, list<string>>, editable: bool} */
    public function forProject(WorkspaceContext $context, string $projectId): array
    {
        if ($this->projects->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        $fields = $this->fields([$projectId]);
        $ids = $this->taskIds->inProject($projectId);

        return [
            'fields' => $fields,
            // Only for the tasks that are in this project now: a task moved out (perhaps into a private
            // project) or into the trash takes its values with it.
            'values' => $this->values(array_column($fields, 'id'), $ids),
            'labels' => $this->labels($ids),
            'editable' => $this->inPlan($context),
        ];
    }

    /** @return array{fields: list<array<string, mixed>>, values: array<string, mixed>, labels: list<string>, editable: bool} */
    public function forTask(WorkspaceContext $context, string $taskId): array
    {
        if ($this->tasks->roleForId($context, $taskId) === null) {
            throw new ResourceNotFound;
        }
        $visible = $this->projects->visibleIds($context, $this->taskIds->projectsOf($taskId));
        $fields = $this->fields($visible);

        return [
            'fields' => $fields,
            'values' => $this->values(array_column($fields, 'id'), [$taskId])[$taskId] ?? (object) [],
            'labels' => $this->labels([$taskId])[$taskId] ?? [],
            'editable' => $this->inPlan($context),
        ];
    }

    /**
     * M6.6 E3: a project's live fields with their options — for a form's editor and its public page.
     * Visibility is the caller's check (the editor's project role; the public form's own project).
     *
     * @return list<array<string, mixed>>
     */
    public function fieldsOf(string $projectId): array
    {
        return $this->fields([$projectId]);
    }

    private function inPlan(WorkspaceContext $context): bool
    {
        return $this->billing->entitlementsFor((string) $context->workspaceId)->enabled('custom_fields.enabled');
    }

    /**
     * @param  list<string>  $projectIds
     * @return list<array<string, mixed>>
     */
    private function fields(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $rows = $this->db->table('custom_fields')->whereIn('project_id', $projectIds)->whereNull('deleted_at')->orderBy('project_id')->orderBy('position')
            ->get(['id', 'project_id', 'name', 'type', 'show_on_cards']);
        $options = $this->db->table('custom_field_options')->whereIn('field_id', $rows->pluck('id'))->whereNull('deleted_at')->orderBy('position')
            ->get(['id', 'field_id', 'name', 'color'])->groupBy(fn (object $o): string => trim((string) $o->field_id));

        return $rows->map(fn (object $f): array => [
            'id' => trim((string) $f->id), 'project_id' => trim((string) $f->project_id), 'name' => (string) $f->name, 'type' => (string) $f->type,
            'show_on_cards' => (bool) $f->show_on_cards,
            'options' => ($options[trim((string) $f->id)] ?? new Collection)->map(fn (object $o): array => ['id' => trim((string) $o->id), 'name' => (string) $o->name, 'color' => (string) $o->color])->values()->all(),
        ])->all();
    }

    /**
     * @param  list<string>  $fieldIds
     * @param  list<string>  $taskIds
     * @return array<string, array<string, mixed>> task id → field id → value
     */
    private function values(array $fieldIds, array $taskIds): array
    {
        if ($fieldIds === [] || $taskIds === []) {
            return [];
        }
        $rows = $this->db->table('task_field_values as v')->join('custom_fields as f', 'f.id', '=', 'v.field_id')->whereIn('v.field_id', $fieldIds)
            ->whereRaw('v.task_id = any(?::char(26)[])', ['{'.implode(',', $taskIds).'}'])
            ->get(['v.task_id', 'v.field_id', 'f.type', 'v.value_text', 'v.value_number', 'v.value_date', 'v.value_bool', 'v.value_sub', 'v.option_id']);
        $values = [];
        foreach ($rows as $row) {
            $task = trim((string) $row->task_id);
            $field = trim((string) $row->field_id);
            $type = FieldType::from((string) $row->type);
            if ($type === FieldType::MultiSelect) {
                $values[$task][$field][] = trim((string) $row->option_id);

                continue;
            }
            $values[$task][$field] = match ($type) {
                FieldType::Text => (string) $row->value_text,
                FieldType::Number => (float) $row->value_number,
                FieldType::Date => substr((string) $row->value_date, 0, 10),
                FieldType::Checkbox => (bool) $row->value_bool,
                FieldType::Person => (string) $row->value_sub,
                FieldType::Select => trim((string) $row->option_id),
            };
        }

        return $values;
    }

    /**
     * @param  list<string>  $taskIds
     * @return array<string, list<string>> task id → label ids
     */
    private function labels(array $taskIds): array
    {
        $labels = [];
        foreach (array_chunk($taskIds, 5000) as $chunk) {
            $rows = $this->db->table('task_labels as tl')->join('labels as l', 'l.id', '=', 'tl.label_id')->whereNull('l.deleted_at')
                ->whereIn('tl.task_id', $chunk)->orderBy('l.name')->get(['tl.task_id', 'tl.label_id']);
            foreach ($rows as $row) {
                $labels[trim((string) $row->task_id)][] = trim((string) $row->label_id);
            }
        }

        return $labels;
    }
}
