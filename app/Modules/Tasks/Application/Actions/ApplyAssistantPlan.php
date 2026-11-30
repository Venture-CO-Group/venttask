<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Domain\Contracts\AssistantProjectWrites;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\Log;

/**
 * M6.9 (ADR-0016, Figma 148:24987 dev note 2, 148:25288 dev note 2): "Apply" — the only place a plan
 * becomes changes. It takes back the very plan that was previewed (its hash, from this person's
 * own recent request), the lines they kept ticked (and a member picked for an unknown person), checks
 * every line again as it is now, and runs them in ONE transaction through the existing Actions
 * (CreateTask, UpdateTask with If-Match, PlaceTask, the Projects module's own) — the same policies,
 * RLS and audit as by hand. Any refusal rolls the whole plan back (the caller shows an error toast).
 * One UndoToken (60 s) takes the whole plan back; the task timelines get one line per task, "with
 * ventTask AI on behalf of" this person.
 */
final class ApplyAssistantPlan
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly AssistantPlans $plans,
        private readonly AssistantProjectWrites $projects,
        private readonly CreateTask $create,
        private readonly UpdateTask $update,
        private readonly PlaceTask $place,
        private readonly TaskView $view,
        private readonly ActivityLog $activities,
        private readonly UndoTokens $undo,
        private readonly WorkspaceIntegrations $integrations,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lines  the plan as previewed (op + args)
     * @param  list<int>  $selected  the lines to apply
     * @param  array<int, string>  $picked  line → member, for an unknown person
     * @return array{undo: IssuedUndo, count: int, project_id: string|null}
     */
    public function handle(WorkspaceContext $context, string $requestId, array $lines, array $selected, array $picked, string $language): array
    {
        PlanWithAssistant::guard($context, $this->integrations);
        $selected = array_values(array_unique(array_map('intval', $selected)));
        sort($selected);
        if ($selected === [] || count($selected) > (int) config('venttask.ai.max_changes', 50) || max($selected) >= count($lines) || min($selected) < 0) {
            throw AssistantRefused::planMismatch();
        }

        return $this->writes->db->transaction(function () use ($context, $requestId, $lines, $selected, $picked, $language): array {
            $request = $this->writes->db->table('ai_requests')->where('id', $requestId)->where('sub', $context->sub)->lockForUpdate()->first();
            if ($request === null || $request->status !== 'planned' || $request->plan_hash !== AssistantPlans::hash($lines)
                || now()->subMinutes((int) config('venttask.ai.plan_ttl_minutes', 30))->greaterThan($request->created_at)) {
                throw AssistantRefused::planMismatch();
            }

            $written = $this->activities->asAssistant(fn (): array => $this->run($context, $lines, $selected, $picked, $language));
            $undo = $this->undo->issue(UndoAssistantPlan::class, ['request_id' => $requestId, ...$written['undo']]);
            $this->writes->db->table('ai_requests')->where('id', $requestId)->update([
                'status' => 'applied', 'applied_at' => now(), 'updated_at' => now(),
                'undo_token_id' => $this->writes->db->table('undo_tokens')->where('token_hash', hash('sha256', $undo->token))->value('id'),
            ]);
            Log::info('ai.applied', ['event' => 'ai.applied', 'workspace_id' => $context->workspaceId, 'ai_request_id' => $requestId, 'changes' => count($selected)]);

            return ['undo' => $undo, 'count' => count($selected), 'project_id' => $written['undo']['projects'][0] ?? null];
        });
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<int>  $selected
     * @param  array<int, string>  $picked
     * @return array{undo: array{projects: list<string>, sections: list<string>, tasks: list<string>, changes: list<array<string, mixed>>}}
     */
    private function run(WorkspaceContext $context, array $lines, array $selected, array $picked, string $language): array
    {
        $checked = $this->plans->check($context, $lines, array_intersect_key($picked, array_flip($selected)));
        $chosen = array_flip($selected);
        foreach ($selected as $i) {
            $line = $checked[$i];
            // Only a line that is ready as it stands now, and whose parent line is applied too.
            if ($line['status'] !== 'ready' || (isset($line['parent']) && ! isset($chosen[$line['parent']]))) {
                throw AssistantRefused::planMismatch();
            }
        }

        $refs = [];
        $undo = ['projects' => [], 'sections' => [], 'tasks' => [], 'changes' => []];
        $versions = [];
        $changes = [];
        foreach ($selected as $i) {
            $a = $checked[$i]['args'];
            $project = isset($a['project_ref']) ? $refs[$a['project_ref']] : ($a['project_id'] ?? null);
            $inNewProject = isset($a['project_ref']);
            $section = isset($a['section_ref']) ? $refs[$a['section_ref']] : ($a['section_id'] ?? null);
            switch ($checked[$i]['op']) {
                case 'project':
                    $refs[$a['ref']] = $this->projects->createProject($context, (string) $a['name'], $a['template_id'] ?? null, $a['start_on'] ?? null, $language);
                    $undo['projects'][] = $refs[$a['ref']];
                    break;
                case 'section':
                    [$id, $created] = $this->projects->section($context, (string) $project, (string) $a['name']);
                    $refs[$a['ref']] = $id;
                    if ($created && ! $inNewProject) {
                        $undo['sections'][] = $id;
                    }
                    break;
                case 'template':
                    $id = $this->projects->applyTaskTemplate($context, (string) $project, (string) $a['template_id'], $section);
                    if (! $inNewProject) {
                        $undo['tasks'][] = $id;
                    }
                    break;
                case 'task':
                    $parent = isset($a['parent_ref']) ? $refs[$a['parent_ref']] : ($a['parent_id'] ?? null);
                    $task = $this->create->handle($context, array_filter([
                        'title' => $a['title'], 'project_id' => $parent === null ? $project : null, 'section_id' => $parent === null ? $section : null, 'parent_id' => $parent,
                        'assignee_sub' => $picked[$i] ?? ($a['assignee_sub'] ?? null), 'start_on' => $a['start_on'] ?? null, 'due_on' => $a['due_on'] ?? null,
                        'priority' => $a['priority'] ?? null, 'type' => $a['type'] ?? null,
                    ], fn ($v): bool => $v !== null));
                    if (isset($a['ref'])) {
                        $refs[$a['ref']] = $task->id;
                    }
                    // Its new project or new parent takes it back with it.
                    if (! isset($a['parent_ref']) && ! $inNewProject) {
                        $undo['tasks'][] = $task->id;
                    }
                    break;
                case 'field':
                    $task = $this->expect($context, (string) $a['task_id'], $versions[$a['task_id']] ?? (int) $a['version']);
                    $changes[$task->id] ??= ['task_id' => $task->id, 'fields' => []];
                    $changes[$task->id]['fields'] += $this->snapshot($task, (string) $a['field']);
                    $value = $a['field'] === 'assignee_sub' ? ($picked[$i] ?? $a['value'] ?? null) : ($a['value'] ?? null);
                    $versions[$task->id] = $this->update->handle($context, $task->id, $task->version, [(string) $a['field'] => $value])->version;
                    break;
                case 'move':
                    $task = $this->expect($context, (string) $a['task_id'], $versions[$a['task_id']] ?? (int) $a['version']);
                    $changes[$task->id] ??= ['task_id' => $task->id, 'fields' => []];
                    $changes[$task->id]['fields'] += $this->snapshot($task, 'completed');
                    $placement = ProjectTask::query()->where('task_id', $task->id)->where('project_id', (string) $a['project_id'])->first();
                    $changes[$task->id]['placement'] ??= $placement === null ? null : ['project_id' => $placement->project_id, 'section_id' => $placement->section_id, 'position' => $placement->position];
                    $this->place->move($context, $task->id, ['project_id' => (string) $a['project_id'], 'section_id' => $section]);
                    $versions[$task->id] = (int) $this->writes->db->table('tasks')->where('id', $task->id)->value('version');
                    break;
            }
        }
        // The Undo only applies while nobody changed these tasks after the plan.
        foreach ($changes as $id => $item) {
            $item['version_after'] = (int) $this->writes->db->table('tasks')->where('id', $id)->value('version');
            if (isset($item['placement'])) {
                $item['placement_after'] = $this->writes->db->table('project_tasks')->where('task_id', $id)->where('project_id', $item['placement']['project_id'])->value('position');
            } else {
                unset($item['placement']);
            }
            $undo['changes'][] = $item;
        }

        return ['undo' => $undo];
    }

    /** The task as the preview showed it (If-Match, rule 7): changed since → 409 with its current state. */
    private function expect(WorkspaceContext $context, string $taskId, int $version): Task
    {
        [$task, $role] = $this->writes->find($context, $taskId);
        if ($task->version !== $version) {
            throw new VersionConflict($this->view->of($task, $role, $context), $task->version);
        }

        return $task;
    }

    /** @return array<string, mixed> exactly what this field's change touches, as it was */
    private function snapshot(Task $task, string $field): array
    {
        return match ($field) {
            'completed' => ['completed_at' => $task->completed_at?->utc()->toIso8601ZuluString(), 'completed_by' => $task->completed_by],
            'due_on' => ['due_on' => $task->due_on?->format('Y-m-d'), 'due_at' => $task->due_at?->utc()->toIso8601ZuluString()],
            'start_on' => ['start_on' => $task->start_on?->format('Y-m-d')],
            default => [$field => $task->{$field}],
        };
    }
}
