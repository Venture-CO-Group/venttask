<?php

declare(strict_types=1);

namespace App\Modules\Projects\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Actions\ApplyTemplate;
use App\Modules\Projects\Application\Actions\CreateProject;
use App\Modules\Projects\Application\Actions\DeleteProject;
use App\Modules\Projects\Application\Actions\ManageSections;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StarterTemplates;
use App\Modules\Projects\Application\Queries\Templates;
use App\Modules\Projects\Domain\Contracts\AssistantProjectWrites;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Projects\Domain\ProjectTemplates;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/** M6.9: the assistant's project writes, each through the Action a person would use. */
final class ActionAssistantProjectWrites implements AssistantProjectWrites
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CreateProject $create,
        private readonly ApplyTemplate $apply,
        private readonly ManageSections $sections,
        private readonly DeleteProject $delete,
        private readonly ProjectAccess $access,
        private readonly Templates $templates,
        private readonly StarterTemplates $starters,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    public function canCreateProject(WorkspaceContext $context): bool
    {
        return ProjectAccess::canCreate($context);
    }

    public function createProject(WorkspaceContext $context, string $name, ?string $templateId, ?string $startOn, string $locale): string
    {
        if ($templateId === null) {
            return $this->create->handle($context, ['name' => $name, 'visibility' => 'workspace'], $locale)->id;
        }
        [$project] = $this->apply->newProject($context, $templateId, ['name' => $name, 'start_on' => $startOn, 'visibility' => 'workspace'], $locale);

        return $project->id;
    }

    public function canManageSections(WorkspaceContext $context, string $projectId): bool
    {
        return $this->access->roleFor($context, $projectId) === ProjectRole::Admin;
    }

    public function section(WorkspaceContext $context, string $projectId, string $name): array
    {
        $existing = $this->sectionNamed($projectId, $name);
        if ($existing !== null) {
            return [$existing, false];
        }

        return [$this->sections->create($context, $projectId, ['name' => mb_substr(trim($name), 0, 120)])->id, true];
    }

    public function sectionNamed(string $projectId, string $name): ?string
    {
        $id = $this->db->table('sections')->where('project_id', $projectId)->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->orderBy('position')->value('id');

        return $id === null ? null : (string) $id;
    }

    public function applyTaskTemplate(WorkspaceContext $context, string $projectId, string $templateId, ?string $sectionId): string
    {
        return $this->apply->intoProject($context, $projectId, $templateId, $sectionId)[0];
    }

    public function templates(WorkspaceContext $context, string $locale): array
    {
        if (! Templates::canUse($context)) {
            return [];
        }
        $out = [];
        foreach ($this->starters->list($locale) as $starter) {
            $out[] = ['id' => (string) $starter['id'], 'kind' => 'project', 'name' => (string) $starter['name']];
        }
        foreach (['project', 'task'] as $kind) {
            foreach ($this->templates->list($context, $kind) as $template) {
                $out[] = ['id' => (string) $template['id'], 'kind' => $kind, 'name' => (string) $template['name']];
            }
        }

        return $out;
    }

    public function templateUsable(WorkspaceContext $context, string $templateId, string $kind): bool
    {
        if (! Templates::canUse($context)) {
            return false;
        }
        if (str_starts_with($templateId, 'starter:')) {
            $key = substr($templateId, 8);

            return $kind === 'project' && $key !== 'blank' && ProjectTemplates::exists($key);
        }
        try {
            $this->templates->find($context, $templateId, $kind);

            return true;
        } catch (ResourceNotFound) {
            return false;
        } catch (Throwable) {
            return false;
        }
    }

    public function trashProjects(WorkspaceContext $context, array $projectIds): void
    {
        foreach ($projectIds as $id) {
            $this->delete->handle($context, $id); // checks again that this person still administers it
        }
    }

    public function dropSections(WorkspaceContext $context, array $sectionIds): void
    {
        foreach ($sectionIds as $id) {
            $row = $this->db->table('sections')->where('id', $id)->first(['id', 'project_id', 'name']);
            if ($row === null || ! $this->canManageSections($context, (string) $row->project_id)) {
                continue; // gone meanwhile, or no longer theirs: it stays (nothing of anyone else is lost)
            }
            $live = $this->db->table('project_tasks')->join('tasks', 'tasks.id', '=', 'project_tasks.task_id')
                ->where('project_tasks.section_id', $id)->whereNull('tasks.deleted_at')->exists();
            if ($live) {
                continue; // someone put work in it since: it stays
            }
            $this->db->table('sections')->where('id', $id)->delete();
            $this->audit->record('section.deleted', $context->workspaceId, 'section', $id, ['name' => $row->name], null, $context->sub);
            $this->outbox->record(new ProjectChanged('sections', (string) $context->workspaceId, (string) $row->project_id, $context->sub));
        }
    }
}
