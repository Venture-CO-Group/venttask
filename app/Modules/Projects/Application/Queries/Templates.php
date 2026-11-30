<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\Models\ProjectTemplate;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.5 T6 (Figma 143:22798 dev note 1, 143:22557 dev note 1): who sees and who manages a template.
 * The workspace's templates are seen by its owners, admins and members (owners and admins manage
 * them); a personal one exists only for its owner — for anyone else it is 404, like another
 * workspace's (RLS). Guests use no templates: a workspace template may hold work a guest was
 * never shown.
 */
final class Templates
{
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
        if ($template === null || ($template->scope === 'personal' && $template->owner_sub !== $context->sub)) {
            throw new ResourceNotFound;
        }

        return $template;
    }

    public static function canManage(WorkspaceContext $context, ProjectTemplate $template): bool
    {
        return $template->scope === 'personal' ? $template->owner_sub === $context->sub : self::canShareWithWorkspace($context);
    }

    /**
     * The workspace's templates and my own, of one kind, by name.
     *
     * @return list<array<string, mixed>>
     */
    public function list(WorkspaceContext $context, string $kind): array
    {
        if (! self::canUse($context)) {
            throw new Forbidden;
        }

        return ProjectTemplate::query()->where('kind', $kind)->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('scope', 'workspace')->orWhere('owner_sub', $context->sub))
            ->orderByRaw('lower(name)')->orderBy('id')->limit(200)
            ->get(['id', 'kind', 'scope', 'owner_sub', 'name', 'description', 'color', 'section_count', 'task_count', 'subtask_count', 'preview', ...($kind === 'task' ? ['payload'] : [])])
            ->map(fn (ProjectTemplate $t): array => self::present($context, $t))->all();
    }

    /** @return array<string, mixed> */
    public static function present(WorkspaceContext $context, ProjectTemplate $t): array
    {
        $task = $t->kind === 'task' ? ($t->payload['task'] ?? null) : null;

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
            'mine' => $t->owner_sub === $context->sub,
            'can_manage' => self::canManage($context, $t),
        ];
    }
}
