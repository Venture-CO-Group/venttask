<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StarterTemplates;
use App\Modules\Projects\Application\Queries\Templates;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\Models\Section;
use App\Modules\Projects\Domain\ProjectTemplates;
use App\Modules\Projects\Domain\TemplatePayload;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.5 T6 (Figma 143:22798, 143:22216): applying a template — one transactional Action (the route
 * takes an Idempotency-Key), with an Undo (rule 4): a new project from a project template or a
 * Venture starter (it goes to the trash), or a task template into a project's section (its tasks
 * go to the trash). The stored payload is normalized — and its descriptions re-checked against the
 * allowlist — again on every apply.
 */
final class ApplyTemplate
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Templates $templates,
        private readonly StarterTemplates $starters,
        private readonly CreateProject $create,
        private readonly WriteTemplate $write,
        private readonly ProjectAccess $access,
        private readonly Messages $messages,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  string  $template  a template id, or "starter:{key}"
     * @param  array{name?: string|null, start_on?: string|null, visibility?: string|null}  $input
     * @return array{0: Project, 1: IssuedUndo}
     */
    public function newProject(WorkspaceContext $context, string $template, array $input, string $locale): array
    {
        if (! ProjectAccess::canCreate($context)) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context, $template, $input, $locale): array {
            $starter = str_starts_with($template, 'starter:') ? substr($template, 8) : null;
            if ($starter !== null) {
                if (! ProjectTemplates::exists($starter) || $starter === 'blank') {
                    throw new ResourceNotFound;
                }
                $payload = $this->starters->payload($starter, $locale);
                $name = $this->messages->text($locale, "templates.name.{$starter}");
                $color = null;
            } else {
                $row = $this->templates->find($context, $template, 'project');
                $payload = TemplatePayload::normalize('project', $row->payload, $context->workspaceId);
                $row->newQuery()->whereKey($row->id)->increment('use_count');
                $name = $row->name;
                $color = $row->color;
            }
            $chosen = trim((string) ($input['name'] ?? ''));
            [$project, $written] = $this->create->create($context, [
                'name' => $chosen !== '' ? $chosen : $name,
                'visibility' => $input['visibility'] ?? 'workspace',
                'default_view' => $payload['default_view'] ?? ($payload['sections'] !== [] ? 'board' : 'list'),
                'color' => $color,
                'template' => $starter,
            ], $locale, $payload, $input['start_on'] ?? null);
            $this->audit->record('template.applied', $context->workspaceId, 'project', $project->id, null, [
                'template' => $starter !== null ? "starter:{$starter}" : $template, 'tasks' => count($written['tasks']),
            ], $context->sub);

            return [$project, $this->undo->issue(UndoApplyTemplate::class, ['kind' => 'project', 'project_id' => $project->id, 'labels' => $written['labels']])];
        });
    }

    /**
     * A task template at the top of a section ("New task ▾"): its task and subtasks.
     *
     * @return array{0: string, 1: IssuedUndo} the new task's id
     */
    public function intoProject(WorkspaceContext $context, string $projectId, string $templateId, ?string $sectionId): array
    {
        return $this->db->transaction(function () use ($context, $projectId, $templateId, $sectionId): array {
            $role = $this->access->roleFor($context, $projectId);
            if ($role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canEditTasks() || ! Templates::canUse($context)) {
                throw new Forbidden;
            }
            if ($sectionId !== null && ! Section::query()->whereKey($sectionId)->where('project_id', $projectId)->exists()) {
                throw new ResourceNotFound;
            }
            $row = $this->templates->find($context, $templateId, 'task');
            if ($row->scope === 'project' && $row->project_id !== $projectId) {
                throw new ResourceNotFound; // a project's template goes into that project only
            }
            $payload = TemplatePayload::normalize('task', $row->payload, $context->workspaceId);
            $row->newQuery()->whereKey($row->id)->increment('use_count'); // "used N×" (M6.10)
            $written = $this->write->task($context, $projectId, $sectionId, $payload, $this->write->today($context->sub));

            $this->audit->record('template.applied', $context->workspaceId, 'project', $projectId, null, ['template' => $templateId, 'tasks' => count($written['tasks'])], $context->sub);
            // One change for the project: boards reload, search indexes the new tasks.
            $this->outbox->record(new ProjectChanged('templated', (string) $context->workspaceId, $projectId, $context->sub));

            return [$written['tasks'][0], $this->undo->issue(UndoApplyTemplate::class, [
                'kind' => 'task', 'project_id' => $projectId, 'tasks' => $written['tasks'], 'labels' => $written['labels'],
            ])];
        });
    }
}
