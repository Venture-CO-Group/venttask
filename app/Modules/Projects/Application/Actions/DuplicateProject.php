<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\CommentCopies;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.10 extra 3 — "Duplicate project…" (Figma 156:26171, dev note 3 of 156:26360): a new project
 * from what was chosen — sections and tasks, subtasks, custom fields (with labels and types),
 * assignees (only those who may be assigned there), dates shifted to a chosen start (day 0 is the
 * source's earliest date), comments (attachments are not copied: a file belongs to one task, the
 * M6.2 decision). One transaction through the template writer (quiet: no notification, follower or
 * activity row), the same visibility as the source, the copier its admin; Undo puts it in the trash.
 * Whoever may create projects and sees the source; another workspace's or an invisible one is 404.
 */
final class DuplicateProject
{
    public const INCLUDE = ['tasks' => true, 'subtasks' => true, 'fields' => true, 'assignees' => false, 'dates' => true, 'comments' => false];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly SaveTemplate $snapshots,
        private readonly CreateProject $create,
        private readonly CommentCopies $comments,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  array{name: string, start_on?: string|null, include?: array<string, bool>}  $input
     * @return array{0: Project, 1: IssuedUndo}
     */
    public function handle(WorkspaceContext $context, string $projectId, array $input, string $locale): array
    {
        if ($this->access->roleFor($context, $projectId, ignoreArchive: true) === null) {
            throw new ResourceNotFound;
        }
        if (! ProjectAccess::canCreate($context)) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context, $projectId, $input, $locale): array {
            $source = Project::query()->find($projectId) ?? throw new ResourceNotFound;
            $include = array_merge(self::INCLUDE, array_intersect_key(array_map(fn ($v): bool => (bool) $v, $input['include'] ?? []), self::INCLUDE));
            $snap = $this->snapshots->duplicateSnapshot($context, $source, $include);
            $anchor = $include['dates'] ? (($input['start_on'] ?? null) ?: $snap['anchor']) : null;

            [$project, $written] = $this->create->create($context, [
                'name' => mb_substr(trim($input['name']), 0, 120),
                'visibility' => $source->visibility,
                'default_view' => $snap['payload']['default_view'] ?? $source->default_view,
                'color' => $source->color,
                'icon' => $source->icon,
            ], $locale, $snap['payload'], $anchor);

            $copied = 0;
            if ($include['comments'] && $include['tasks'] && count($snap['sources']) === count($written['tasks'])) {
                $copied = $this->comments->copy($context, array_combine($snap['sources'], $written['tasks']));
            }
            $this->audit->record('project.duplicated', $context->workspaceId, 'project', $project->id, null, [
                'from' => $projectId, 'tasks' => count($written['tasks']), 'comments' => $copied, 'include' => array_keys(array_filter($include)),
            ], $context->sub);

            return [$project, $this->undo->issue(UndoApplyTemplate::class, ['kind' => 'project', 'project_id' => $project->id, 'labels' => $written['labels']])];
        });
    }
}
