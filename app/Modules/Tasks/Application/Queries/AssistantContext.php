<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Contracts\AssistantProjectWrites;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.9 (ADR-0016, Figma 148:24987 dev note 1): the only workspace data the model ever sees —
 * minimised. It holds: the projects (live, not archived) and their sections this person can see,
 * the workspace's people by name and sub, the templates they may use (all names and ids); today,
 * the time zone and the language. Tasks only from projects the prompt names, and only the ones this
 * person sees: title and plain fields — never a description, comment, file, e-mail address, another
 * workspace's row (RLS), a private task they cannot see, or a secret.
 */
final class AssistantContext
{
    private const MAX_PROJECTS = 300;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly TaskAccess $tasks,
        private readonly WorkspaceMembers $members,
        private readonly AssistantProjectWrites $writes,
        private readonly UserClock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function build(WorkspaceContext $context, string $prompt, string $language): array
    {
        [$sql, $bindings] = $this->projects->visibleSql($context, 'p');
        $projects = $this->db->select(
            "select p.id, p.name from projects p where p.workspace_id = ? and p.archived_at is null and {$sql} order by lower(p.name), p.id limit ".self::MAX_PROJECTS,
            [$context->workspaceId, ...$bindings],
        );
        $ids = array_map(fn (object $p): string => (string) $p->id, $projects);
        $sections = [];
        if ($ids !== []) {
            foreach ($this->db->table('sections')->whereIn('project_id', $ids)->orderBy('position')->get(['id', 'project_id', 'name']) as $s) {
                $sections[(string) $s->project_id][] = ['id' => (string) $s->id, 'name' => (string) $s->name];
            }
        }
        $named = [];
        $haystack = mb_strtolower($prompt);
        foreach ($projects as $p) {
            if (mb_strlen(trim((string) $p->name)) >= 2 && str_contains($haystack, mb_strtolower(trim((string) $p->name)))) {
                $named[] = (string) $p->id;
            }
        }

        return [
            'today' => $this->clock->today($context->sub)->format('Y-m-d'),
            'weekday' => $this->clock->today($context->sub)->format('l'),
            'timezone' => $this->clock->timeZone($context->sub)->getName(),
            'language' => $language,
            'me' => $context->sub,
            'projects' => array_map(fn (object $p): array => ['id' => (string) $p->id, 'name' => (string) $p->name, 'sections' => $sections[(string) $p->id] ?? []], $projects),
            // Names and subs only: no e-mail address, no role, no photo.
            'members' => array_values(array_map(fn (array $m): array => ['sub' => $m['sub'], 'name' => $m['name']], array_filter($this->members->handle($context), fn (array $m): bool => $m['name'] !== ''))),
            'templates' => $this->writes->templates($context, $language),
            'tasks' => $this->tasksOf($context, $named),
        ];
    }

    /**
     * The open top-level tasks of the projects the prompt names, as this person sees them.
     *
     * @param  list<string>  $projectIds
     * @return list<array<string, mixed>>
     */
    private function tasksOf(WorkspaceContext $context, array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        [$sql, $bindings] = $this->tasks->visibleSql($context, 't');
        $rows = $this->db->select(
            "select t.id, t.title, pt.project_id, pt.section_id, t.assignee_sub, t.start_on, t.due_on, t.due_at, t.priority
             from tasks t join project_tasks pt on pt.task_id = t.id
             where t.workspace_id = ? and pt.project_id = any(?::char(26)[]) and t.parent_id is null and t.deleted_at is null and t.completed_at is null and {$sql}
             order by pt.project_id, pt.section_id nulls first, pt.position limit ".max(1, (int) config('venttask.ai.max_context_tasks', 200)),
            [$context->workspaceId, '{'.implode(',', $projectIds).'}', ...$bindings],
        );
        $zone = $this->clock->timeZone($context->sub);

        return array_map(fn (object $t): array => [
            'id' => trim((string) $t->id),
            'title' => (string) $t->title,
            'project_id' => trim((string) $t->project_id),
            'section_id' => $t->section_id === null ? null : trim((string) $t->section_id),
            'assignee_sub' => $t->assignee_sub,
            'start_on' => $t->start_on === null ? null : substr((string) $t->start_on, 0, 10),
            'due_on' => $t->due_on !== null ? substr((string) $t->due_on, 0, 10) : ($t->due_at === null ? null : (new \DateTimeImmutable((string) $t->due_at))->setTimezone($zone)->format('Y-m-d')),
            'priority' => (string) $t->priority,
        ], $rows);
    }
}
