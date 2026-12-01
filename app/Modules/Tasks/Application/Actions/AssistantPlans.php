<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Projects\Domain\Contracts\AssistantProjectWrites;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Assistant\AssistantTools;
use App\Modules\Tasks\Domain\Assistant\InvalidToolCall;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.9 (ADR-0016): from the model's tool calls to a plan the person reviews, and the same checks
 * again when they apply it. A plan is a list of lines, ONE change each:
 *
 *   project · section · task (a new task or subtask) · template (a task template into a project)
 *   field (one field of an existing task: title, priority, completed, assignee_sub, start_on,
 *   due_on — with the task's version for If-Match) · move (an existing task to another section)
 *
 * Every line gets a status: ready, or why it cannot be applied — invalid (not the tool's shape, or
 * it depends on a line that is not ready), not_found (an id this person cannot see: the line names
 * nothing), forbidden (visible, but they cannot change it — counted, never more), unknown_person /
 * unknown_project (the model did not find who or what the prompt named: shown with the person's own
 * words, never guessed). The view of a line is what the preview shows: names, before → after.
 */
final class AssistantPlans
{
    public const OPS = ['project', 'section', 'task', 'template', 'field', 'move'];

    public const FIELDS = ['title', 'priority', 'completed', 'assignee_sub', 'start_on', 'due_on'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AssistantProjectWrites $projects,
        private readonly ProjectAccess $access,
        private readonly ProjectSections $sections,
        private readonly TaskAccess $tasks,
        private readonly MembershipRole $members,
    ) {}

    /**
     * The model's calls as plan lines (not yet checked against the workspace): a call that is not
     * one of the tools or not its shape is one invalid line; a change of several fields, or several
     * subtasks, is one line each.
     *
     * @param  list<array{name: string, input: mixed}>  $calls
     * @return list<array{op: string, args: array<string, mixed>, reason?: string}>
     */
    public function lines(array $calls): array
    {
        $out = [];
        foreach ($calls as $call) {
            try {
                $a = AssistantTools::check($call['name'], $call['input']);
            } catch (InvalidToolCall $e) {
                $out[] = ['op' => 'invalid', 'args' => [], 'reason' => $e->reason];

                continue;
            }
            switch ($call['name']) {
                case 'create_project':
                    $out[] = ['op' => 'project', 'args' => $a];
                    break;
                case 'create_section':
                    $out[] = ['op' => 'section', 'args' => $a];
                    break;
                case 'create_task':
                    $out[] = ['op' => 'task', 'args' => $a];
                    break;
                case 'add_subtasks':
                    foreach ($a['titles'] as $title) {
                        $out[] = ['op' => 'task', 'args' => ['title' => $title, ...array_intersect_key($a, array_flip(['parent_id', 'parent_ref']))]];
                    }
                    break;
                case 'apply_template':
                    $out[] = ['op' => 'template', 'args' => $a];
                    break;
                case 'move_task':
                    $out[] = ['op' => 'move', 'args' => $a];
                    break;
                case 'update_task':
                    foreach (['title', 'priority', 'completed'] as $field) {
                        if (array_key_exists($field, $a)) {
                            $out[] = ['op' => 'field', 'args' => ['task_id' => $a['task_id'], 'field' => $field, 'value' => $a[$field]]];
                        }
                    }
                    break;
                case 'assign':
                    $out[] = ['op' => 'field', 'args' => ['task_id' => $a['task_id'], 'field' => 'assignee_sub', 'value' => $a['assignee_sub'] ?? null, ...(isset($a['unknown_assignee']) ? ['unknown_assignee' => $a['unknown_assignee']] : [])]];
                    break;
                case 'set_dates':
                    foreach (['start_on' => 'clear_start', 'due_on' => 'clear_due'] as $field => $clear) {
                        if (array_key_exists($field, $a) || array_key_exists($clear, $a)) {
                            $out[] = ['op' => 'field', 'args' => ['task_id' => $a['task_id'], 'field' => $field, 'value' => $a[$field] ?? null]];
                        }
                    }
                    break;
            }
        }

        return $out;
    }

    /**
     * Checks every line against what this person may see and do now, in order (a ref names a line
     * before it). Field and move lines get the task's version the first time (kept on re-check).
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<int, string>  $picked  line index → the member the person picked for an unknown person
     * @return list<array{i: int, op: string, args: array<string, mixed>, status: string, view: array<string, mixed>, parent?: int}>
     */
    public function check(WorkspaceContext $context, array $lines, array $picked = []): array
    {
        $refs = [];
        $out = [];
        foreach (array_values($lines) as $i => $line) {
            $op = (string) ($line['op'] ?? '');
            $args = is_array($line['args'] ?? null) ? $line['args'] : [];
            $row = ['i' => $i, 'op' => in_array($op, self::OPS, true) ? $op : 'invalid', 'args' => $args, 'status' => 'invalid', 'view' => []];
            if ($row['op'] !== 'invalid') {
                try {
                    [$status, $view, $parent, $ref] = match ($op) {
                        'project' => $this->project($context, $args, $refs),
                        'section' => $this->section($context, $args, $refs),
                        'task' => $this->task($context, $args, $refs, $picked[$i] ?? null),
                        'template' => $this->template($context, $args, $refs),
                        'field' => $this->field($context, $args, $picked[$i] ?? null, $row),
                        'move' => $this->move($context, $args, $refs, $row),
                        default => throw new InvalidToolCall('invalid_arguments'),
                    };
                    $row['status'] = $status;
                    $row['view'] = $status === 'not_found' ? [] : $view;
                    if ($parent !== null) {
                        $row['parent'] = $parent;
                    }
                    if ($ref !== null) {
                        $refs[$ref] = ['i' => $i, 'op' => $op, 'ready' => $status === 'ready', 'project' => $view['_project'] ?? null];
                    }
                } catch (InvalidToolCall) {
                    $row['status'] = 'invalid';
                    $row['view'] = [];
                }
            }
            unset($row['view']['_project']);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * The fingerprint of a plan's lines (what the model proposed and the versions it was shown
     * with): Apply takes only the very plan that was previewed.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public static function hash(array $lines): string
    {
        $canon = array_map(fn (array $l): array => ['op' => (string) ($l['op'] ?? ''), 'args' => self::sorted(is_array($l['args'] ?? null) ? $l['args'] : [])], array_values($lines));

        return hash('sha256', json_encode($canon, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    private static function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     * @return array{0: string, 1: array<string, mixed>, 2: int|null, 3: string|null}
     */
    private function project(WorkspaceContext $context, array $a, array $refs): array
    {
        $ref = $this->newRef($a, $refs);
        $view = ['name' => (string) $a['name'], 'start_on' => $a['start_on'] ?? null, '_project' => 'ref:'.$ref];
        if (! $this->projects->canCreateProject($context)) {
            return ['forbidden', $view, null, $ref];
        }
        if (isset($a['template_id'])) {
            if (! $this->projects->templateUsable($context, (string) $a['template_id'], 'project')) {
                return ['not_found', $view, null, $ref];
            }
            $view['template'] = $this->templateName($context, (string) $a['template_id']);
        }

        return ['ready', $view, null, $ref];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     * @return array{0: string, 1: array<string, mixed>, 2: int|null, 3: string|null}
     */
    private function section(WorkspaceContext $context, array $a, array $refs): array
    {
        $ref = $this->newRef($a, $refs);
        $view = ['name' => (string) $a['name']];
        if (isset($a['unknown_project'])) {
            return ['unknown_project', [...$view, 'unknown_project' => $a['unknown_project']], null, $ref];
        }
        [$status, $project, $parent, $projectView] = $this->projectOf($context, $a, $refs, admin: true);
        $view += $projectView;
        $view['_project'] = $project;

        return [$status, $view, $parent, $ref];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     * @return array{0: string, 1: array<string, mixed>, 2: int|null, 3: string|null}
     */
    private function task(WorkspaceContext $context, array $a, array $refs, ?string $picked): array
    {
        $ref = isset($a['ref']) ? $this->newRef($a, $refs) : null;
        $view = ['title' => (string) $a['title'], 'start_on' => $a['start_on'] ?? null, 'due_on' => $a['due_on'] ?? null, 'priority' => $a['priority'] ?? null, 'type' => $a['type'] ?? null];
        if (isset($a['start_on'], $a['due_on']) && $a['start_on'] > $a['due_on']) {
            throw new InvalidToolCall('invalid_arguments');
        }
        $status = 'ready';
        $parent = null;
        $project = null;
        if (isset($a['unknown_project'])) {
            $status = 'unknown_project';
            $view['unknown_project'] = $a['unknown_project'];
        } elseif (isset($a['parent_ref'])) {
            $target = $this->refOf($refs, (string) $a['parent_ref'], 'task');
            $parent = $target['i'];
            $status = $target['ready'] ? 'ready' : 'invalid';
            $project = $target['project'];
        } elseif (isset($a['parent_id'])) {
            $task = Task::query()->whereKey((string) $a['parent_id'])->first();
            $role = $task === null ? null : $this->tasks->roleFor($context, $task);
            if ($task === null || $role === null) {
                return ['not_found', [], null, $ref];
            }
            $view['parent_title'] = $task->title;
            $status = $role->canEditTasks() ? 'ready' : 'forbidden';
            $project = $this->firstProject($context, $task->root_id);
        } elseif (isset($a['project_id']) || isset($a['project_ref'])) {
            [$status, $project, $parent, $projectView] = $this->projectOf($context, $a, $refs, admin: false);
            $view += $projectView;
            if ($status === 'ready' && (isset($a['section_id']) || isset($a['section_ref']))) {
                [$status, $sectionView, $sectionParent] = $this->sectionIn($a, $refs, (string) $project);
                $view += $sectionView;
                $parent = $sectionParent ?? $parent;
            }
        }
        if ($status === 'ready' || $status === 'unknown_project') {
            [$personStatus, $personView] = $this->person($context, $a['assignee_sub'] ?? $picked, $picked === null ? ($a['unknown_assignee'] ?? null) : null);
            $view += $personView;
            if ($status === 'ready') {
                $status = $personStatus;
            }
        }
        if ($status === 'unknown_person') {
            $view += $this->membersIn($project);
        }
        $view['_project'] = $project;

        return [$status, $view, $parent, $ref];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     * @return array{0: string, 1: array<string, mixed>, 2: int|null, 3: string|null}
     */
    private function template(WorkspaceContext $context, array $a, array $refs): array
    {
        $view = [];
        if (isset($a['unknown_project'])) {
            return ['unknown_project', ['unknown_project' => $a['unknown_project']], null, null];
        }
        if (! $this->projects->templateUsable($context, (string) $a['template_id'], 'task')) {
            return ['not_found', [], null, null];
        }
        $view['template'] = $this->templateName($context, (string) $a['template_id']);
        [$status, $project, $parent, $projectView] = $this->projectOf($context, $a, $refs, admin: false);
        $view += $projectView;
        if ($status === 'ready' && (isset($a['section_id']) || isset($a['section_ref']))) {
            [$status, $sectionView, $sectionParent] = $this->sectionIn($a, $refs, (string) $project);
            $view += $sectionView;
            $parent = $sectionParent ?? $parent;
        }

        return [$status, $view, $parent, null];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $row  gets the task's version the first time
     * @return array{0: string, 1: array<string, mixed>, 2: null, 3: null}
     */
    private function field(WorkspaceContext $context, array $a, ?string $picked, array &$row): array
    {
        $field = (string) ($a['field'] ?? '');
        if (! in_array($field, self::FIELDS, true) || ! is_string($a['task_id'] ?? null)) {
            throw new InvalidToolCall('invalid_arguments');
        }
        $task = Task::query()->whereKey($a['task_id'])->first();
        $role = $task === null ? null : $this->tasks->roleFor($context, $task);
        if ($task === null || $role === null) {
            return ['not_found', [], null, null];
        }
        $row['args']['version'] ??= $task->version;
        $value = $field === 'assignee_sub' && $picked !== null ? $picked : ($a['value'] ?? null);
        $this->fieldValue($field, $value);
        $view = ['title' => $task->title, 'field' => $field, 'before' => $this->current($task, $field), 'after' => $value];
        $allowed = $field === 'completed' ? TaskAccess::canComplete($role, $task, $context) : $role->canEditTasks();
        if (! $allowed) {
            return ['forbidden', ['title' => $task->title], null, null];
        }
        if ($field === 'start_on' && $value !== null && $task->due_on !== null && $value > $task->due_on->format('Y-m-d')) {
            throw new InvalidToolCall('invalid_arguments');
        }
        if ($field === 'assignee_sub') {
            $view['before'] = $task->assignee_sub;
            if ($value === null && isset($a['unknown_assignee'])) {
                $project = $this->firstProject($context, $task->root_id);

                return ['unknown_person', [...$view, 'unknown_assignee' => $a['unknown_assignee'], ...($project === null ? [] : ['project' => (string) $this->db->table('projects')->where('id', $project)->value('name')]), ...$this->membersIn($project)], null, null];
            }
            if ($value !== null && $this->members->of((string) $value, (string) $context->workspaceId) === null) {
                throw new InvalidToolCall('invalid_arguments');
            }
        }

        return ['ready', $view, null, null];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     * @param  array<string, mixed>  $row
     * @return array{0: string, 1: array<string, mixed>, 2: int|null, 3: null}
     */
    private function move(WorkspaceContext $context, array $a, array $refs, array &$row): array
    {
        $task = Task::query()->whereKey((string) $a['task_id'])->first();
        $role = $task === null ? null : $this->tasks->roleFor($context, $task);
        if ($task === null || $role === null) {
            return ['not_found', [], null, null];
        }
        $row['args']['version'] ??= $task->version;
        $placement = ProjectTask::query()->where('task_id', $task->id)->when(isset($a['project_id']), fn ($q) => $q->where('project_id', $a['project_id']))->orderBy('project_id')->first();
        if ($placement === null) {
            throw new InvalidToolCall('invalid_arguments'); // not in that project: moving is within a project
        }
        $row['args']['project_id'] ??= $placement->project_id;
        $projectRole = $this->access->roleFor($context, $placement->project_id);
        if ($projectRole === null) {
            return ['not_found', [], null, null];
        }
        $before = $placement->section_id === null ? null : ($this->sectionName((string) $placement->section_id));
        if (! $projectRole->canEditTasks()) {
            return ['forbidden', ['title' => $task->title], null, null];
        }
        [$status, $sectionView, $parent] = $this->sectionIn($a, $refs, $placement->project_id);

        return [$status, ['title' => $task->title, 'field' => 'section', 'before' => $before, 'after' => $sectionView['section'] ?? null], $parent, null];
    }

    /**
     * The project a line goes into: an existing one this person can see (and edit, or administer
     * for a section), or one the plan creates.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     * @return array{0: string, 1: string|null, 2: int|null, 3: array<string, mixed>}
     */
    private function projectOf(WorkspaceContext $context, array $a, array $refs, bool $admin): array
    {
        if (isset($a['project_ref'])) {
            $target = $this->refOf($refs, (string) $a['project_ref'], 'project');

            return [$target['ready'] ? 'ready' : 'invalid', 'ref:'.$a['project_ref'], $target['i'], []];
        }
        $id = (string) ($a['project_id'] ?? '');
        $role = $id === '' ? null : $this->access->roleFor($context, $id);
        if ($role === null) {
            return ['not_found', null, null, []];
        }
        $name = (string) $this->db->table('projects')->where('id', $id)->value('name');
        $ok = $admin ? $role === ProjectRole::Admin : $role->canEditTasks();

        return [$ok ? 'ready' : 'forbidden', $id, null, ['project' => $name]];
    }

    /**
     * The section a line goes into: one of the project's own, or one the plan creates in the same project.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     * @return array{0: string, 1: array<string, mixed>, 2: int|null}
     */
    private function sectionIn(array $a, array $refs, string $project): array
    {
        if (isset($a['section_ref'])) {
            $target = $this->refOf($refs, (string) $a['section_ref'], 'section');
            if ($target['project'] !== $project) {
                throw new InvalidToolCall('invalid_arguments');
            }

            return [$target['ready'] ? 'ready' : 'invalid', [], $target['i']];
        }
        $section = isset($a['section_id']) ? $this->sections->find((string) $a['section_id']) : null;
        if ($section === null || $section['project_id'] !== $project) {
            return ['not_found', [], null];
        }

        return ['ready', ['section' => $this->sectionName($section['id'])], null];
    }

    /**
     * Figma 162:26644 dev note 4: for the "Pick a member" list, who of the workspace is a member of the
     * line's (existing) project — subs only, the names come with the plan's people. A project the plan
     * creates has nobody yet: no key.
     *
     * @return array{in_project?: list<string>}
     */
    private function membersIn(?string $project): array
    {
        if ($project === null || str_starts_with($project, 'ref:')) {
            return [];
        }

        return ['in_project' => $this->db->table('project_members')->where('project_id', $project)->orderBy('sub')->pluck('sub')->map(fn ($s): string => (string) $s)->values()->all()];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function person(WorkspaceContext $context, mixed $sub, mixed $unknown): array
    {
        if (is_string($unknown)) {
            return ['unknown_person', ['unknown_assignee' => $unknown]];
        }
        if ($sub === null) {
            return ['ready', []];
        }
        if (! is_string($sub) || $this->members->of($sub, (string) $context->workspaceId) === null) {
            throw new InvalidToolCall('invalid_arguments');
        }

        return ['ready', ['assignee' => $sub]];
    }

    private function fieldValue(string $field, mixed $value): void
    {
        $ok = match ($field) {
            'title' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 500,
            'priority' => is_string($value) && in_array($value, AssistantTools::PRIORITIES, true),
            'completed' => is_bool($value),
            'assignee_sub' => $value === null || (is_string($value) && preg_match('/^[A-Za-z0-9:._@|-]{1,255}$/', $value) === 1),
            'start_on', 'due_on' => $value === null || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1),
            default => false,
        };
        if (! $ok) {
            throw new InvalidToolCall('invalid_arguments');
        }
    }

    private function current(Task $task, string $field): mixed
    {
        return match ($field) {
            'completed' => $task->completed_at !== null,
            'start_on' => $task->start_on?->format('Y-m-d'),
            'due_on' => $task->due_on?->format('Y-m-d') ?? $task->due_at?->utc()->toIso8601ZuluString(),
            default => $task->{$field},
        };
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, array<string, mixed>>  $refs
     */
    private function newRef(array $a, array $refs): string
    {
        $ref = (string) ($a['ref'] ?? '');
        if ($ref === '' || isset($refs[$ref])) {
            throw new InvalidToolCall('invalid_arguments'); // a handle used twice
        }

        return $ref;
    }

    /**
     * @param  array<string, array<string, mixed>>  $refs
     * @return array<string, mixed>
     */
    private function refOf(array $refs, string $ref, string $op): array
    {
        $target = $refs[$ref] ?? null;
        if ($target === null || $target['op'] !== $op) {
            throw new InvalidToolCall('invalid_arguments'); // names nothing this plan creates before it
        }

        return $target;
    }

    /**
     * The first of the task's projects this person can see (closing review, security #2): a task in a
     * public and a private project never names or lists the private one to someone outside it.
     */
    private function firstProject(WorkspaceContext $context, string $rootId): ?string
    {
        foreach ($this->db->table('project_tasks')->where('task_id', $rootId)->orderBy('project_id')->pluck('project_id') as $id) {
            if ($this->access->roleFor($context, trim((string) $id)) !== null) {
                return trim((string) $id);
            }
        }

        return null;
    }

    private function sectionName(string $id): ?string
    {
        $name = $this->db->table('sections')->where('id', $id)->value('name');

        return $name === null ? null : (string) $name;
    }

    private function templateName(WorkspaceContext $context, string $id): ?string
    {
        foreach ($this->projects->templates($context, app()->getLocale()) as $template) {
            if ($template['id'] === $id) {
                return $template['name'];
            }
        }

        return null;
    }
}
