<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\Models\ProjectTemplate;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.5 T6 (Figma 143:22798 dev note 1, 143:22557 dev note 1): who sees and who manages a template.
 * The workspace's templates are seen by its owners, admins and members (owners and admins manage
 * them); a personal one exists only for its owner — for anyone else it is 404, like another
 * workspace's (RLS). Guests use no templates: a workspace template may hold work a guest was
 * never shown.
 *
 * M6.10 (Figma 156:26037, 156:26299; dev note 2 of 156:26360): a third scope, one project's — seen
 * by whoever sees that project (rule 2: a private project's template is 404 for anyone else) and
 * managed by its author, the project's admins and the workspace's owners and admins. Workspace
 * templates stay the owners' and admins' to manage; members see them without the ··· menu.
 */
final class Templates
{
    public function __construct(private readonly ProjectAccess $access) {}

    public static function canUse(WorkspaceContext $context): bool
    {
        return in_array($context->role, ['owner', 'admin', 'member'], true);
    }

    public static function canShareWithWorkspace(WorkspaceContext $context): bool
    {
        return in_array($context->role, ['owner', 'admin'], true);
    }

    /** The template, when this person sees it (else 404). */
    public function find(WorkspaceContext $context, string $id, ?string $kind = null, bool $trashed = false): ProjectTemplate
    {
        $template = self::canUse($context) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1
            ? ProjectTemplate::query()->whereKey($id)->when($kind !== null, fn ($q) => $q->where('kind', $kind))
                ->when($trashed, fn ($q) => $q->whereNotNull('deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->first()
            : null;
        if ($template === null || ($template->scope === 'personal' && $template->owner_sub !== $context->sub)
            || ($template->scope === 'project' && $this->access->roleFor($context, (string) $template->project_id) === null)) {
            throw new ResourceNotFound;
        }

        return $template;
    }

    public function canManage(WorkspaceContext $context, ProjectTemplate $template): bool
    {
        return match ($template->scope) {
            'personal' => $template->owner_sub === $context->sub,
            'project' => $template->owner_sub === $context->sub || self::canShareWithWorkspace($context)
                || $this->access->roleFor($context, (string) $template->project_id) === ProjectRole::Admin,
            default => self::canShareWithWorkspace($context),
        };
    }

    /**
     * The workspace's templates and my own, of one kind, by name — and, given a project I see, its
     * own templates (M6.10). Another project's never come along.
     *
     * @return list<array<string, mixed>>
     */
    public function list(WorkspaceContext $context, string $kind, ?string $projectId = null): array
    {
        if (! self::canUse($context)) {
            throw new Forbidden;
        }
        $project = $projectId !== null && $this->access->roleFor($context, $projectId) !== null ? $projectId : null;

        return ProjectTemplate::query()->where('kind', $kind)->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('scope', 'workspace')->orWhere(fn ($p) => $p->where('scope', 'personal')->where('owner_sub', $context->sub))
                ->when($project !== null, fn ($o) => $o->orWhere(fn ($p) => $p->where('scope', 'project')->where('project_id', $project))))
            ->orderByRaw('lower(name)')->orderBy('id')->limit(200)
            // Closing review R7: the counts, the task's title and type come from the database — the
            // (up to 5 MB) payloads are never loaded for a list.
            ->select(['id', 'kind', 'scope', 'owner_sub', 'project_id', 'name', 'description', 'color', 'section_count', 'task_count', 'subtask_count', 'use_count', 'preview'])
            ->selectRaw("payload->'task'->>'title' as task_title, payload->'task'->>'type' as task_type, (payload->'task') is not null as has_task")
            ->selectRaw("case when kind = 'task' and jsonb_typeof(payload->'task') = 'object' then ".self::countSql("payload->'task'->'values'").' else '.self::countSql("payload->'fields'").' end as field_count')
            ->get()
            ->map(fn (ProjectTemplate $t): array => $this->present($context, $t))->all();
    }

    /** The number of entries of a JSON list or object (0 for anything else) — SQL. */
    private static function countSql(string $json): string
    {
        return "(case jsonb_typeof({$json}) when 'array' then jsonb_array_length({$json}) when 'object' then (select count(*) from jsonb_object_keys({$json}))::int else 0 end)";
    }

    /** @return array<string, mixed> */
    public function present(WorkspaceContext $context, ProjectTemplate $t): array
    {
        if ($t->getAttribute('field_count') !== null) {
            // A list row (R7): computed in SQL, the payload not loaded.
            $task = $t->kind === 'task' && (bool) $t->getAttribute('has_task')
                ? ['title' => $t->getAttribute('task_title'), 'type' => $t->getAttribute('task_type') ?? 'task'] : null;
            $fields = (int) $t->getAttribute('field_count');
        } else {
            $task = $t->kind === 'task' ? ($t->payload['task'] ?? null) : null;
            // "5 fields": the field values a task template sets; a project template's fields.
            $fields = is_array($task) ? count((array) ($task['values'] ?? [])) : count((array) ($t->payload['fields'] ?? []));
        }

        return [
            'id' => $t->id,
            'kind' => $t->kind,
            'scope' => $t->scope,
            'name' => $t->name,
            'description' => $t->description,
            'color' => $t->color,
            'sections' => $t->section_count,
            'tasks' => $t->task_count,
            'subtasks' => $t->subtask_count,
            'preview' => $t->preview,
            // A task template's own title and type (the "New task ▾" menu shows them; the optimistic row uses the title).
            'title' => is_array($task) ? (string) ($task['title'] ?? '') : null,
            'type' => is_array($task) ? (string) ($task['type'] ?? 'task') : null,
            'project_id' => $t->project_id,
            'fields' => $fields,
            'used' => (int) ($t->use_count ?? 0),
            'mine' => $t->owner_sub === $context->sub,
            'can_manage' => $this->canManage($context, $t),
        ];
    }
}
