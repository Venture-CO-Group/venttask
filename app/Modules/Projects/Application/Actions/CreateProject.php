<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\Models\ProjectMember;
use App\Modules\Projects\Domain\Models\Section;
use App\Modules\Projects\Domain\ProjectTemplates;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** spec 7.1: a new project, optionally from a template; its creator is project admin (spec 5.2). */
final class CreateProject
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly Messages $messages,
        private readonly TemplateTaskWriter $tasks,
    ) {}

    /** @param  array{name: string, visibility?: string, default_view?: string, color?: string|null, icon?: string|null, template?: string|null, tutorial?: bool}  $data */
    public function handle(WorkspaceContext $context, array $data, string $locale): Project
    {
        if (! ProjectAccess::canCreate($context)) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context, $data, $locale): Project {
            $template = $data['template'] ?? null;
            $project = Project::query()->create([
                'workspace_id' => $context->workspaceId,
                'name' => $data['name'],
                'visibility' => $data['visibility'] ?? 'workspace',
                'default_view' => $data['default_view'] ?? ($template !== null && $template !== 'blank' ? 'board' : 'list'),
                'color' => $data['color'] ?? null,
                'icon' => $data['icon'] ?? null,
                'template' => $template,
                'created_by' => $context->sub,
            ]);
            ProjectMember::query()->create([
                'workspace_id' => $context->workspaceId, 'project_id' => $project->id, 'sub' => $context->sub, 'role' => 'admin',
            ]);

            $titles = [];
            $position = null;
            foreach ($template !== null ? ProjectTemplates::sections($template) : [] as $section) {
                $position = FractionalIndex::between($position, null);
                $row = Section::query()->create([
                    'workspace_id' => $context->workspaceId,
                    'project_id' => $project->id,
                    'name' => $this->messages->text($locale, $section['name']),
                    'position' => $position,
                    'is_done_column' => $section['done'],
                ]);
                $titles[$row->id] = array_map(fn (string $key): string => $this->messages->text($locale, $key), $section['tasks']);
            }
            if ($data['tutorial'] ?? false) {
                // spec 12 step 3: three tasks that teach by being done — tick, drag, quick add — at the top of the first column.
                $tutorial = array_map(fn (string $key): string => $this->messages->text($locale, "templates.tutorial.{$key}"), ['tick', 'drag', 'add']);
                $first = array_key_first($titles);
                $titles = $first === null ? ['' => $tutorial] : [$first => [...$tutorial, ...$titles[$first]], ...array_slice($titles, 1, null, true)];
            }
            if (array_filter($titles) !== []) {
                $this->tasks->write($context, $project->id, $titles);
            }

            $this->audit->record('project.created', $context->workspaceId, 'project', $project->id, null, [
                'name' => $project->name, 'visibility' => $project->visibility, 'template' => $template,
            ], $context->sub);
            $this->outbox->record(new ProjectChanged('created', (string) $context->workspaceId, $project->id, $context->sub));

            return $project->refresh();
        });
    }
}
