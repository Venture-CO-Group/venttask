<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StarterTemplates;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\Models\ProjectMember;
use App\Modules\Projects\Domain\ProjectColor;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** spec 7.1: a new project, optionally from a template; its creator is project admin (spec 5.2). */
final class CreateProject
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly StarterTemplates $starters,
        private readonly WriteTemplate $write,
    ) {}

    /** @param  array{name: string, visibility?: string, default_view?: string, color?: string|null, icon?: string|null, template?: string|null, tutorial?: bool}  $data */
    public function handle(WorkspaceContext $context, array $data, string $locale): Project
    {
        return $this->create($context, $data, $locale)[0];
    }

    /**
     * M6.5 T6: a starter key ($data['template']) is written through the same template writer as a
     * saved template ($payload, from ApplyTemplate) — one path for both, and for the onboarding.
     *
     * @param  array{name: string, visibility?: string, default_view?: string, color?: string|null, icon?: string|null, template?: string|null, tutorial?: bool}  $data
     * @param  array<string, mixed>|null  $payload  a normalized project template payload
     * @param  string|null  $anchor  the start date its day offsets count from (Y-m-d; null = today)
     * @return array{0: Project, 1: array{tasks: list<string>, labels: list<string>}}
     */
    public function create(WorkspaceContext $context, array $data, string $locale, ?array $payload = null, ?string $anchor = null): array
    {
        if (! ProjectAccess::canCreate($context)) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context, $data, $locale, $payload, $anchor): array {
            $template = $data['template'] ?? null;
            if ($payload === null && $template !== null) {
                $payload = $this->starters->payload($template, $locale, (bool) ($data['tutorial'] ?? false));
            } elseif ($payload === null && ($data['tutorial'] ?? false)) {
                $payload = $this->starters->payload('blank', $locale, true);
            }
            $project = Project::query()->create([
                'workspace_id' => $context->workspaceId,
                'name' => $data['name'],
                'visibility' => $data['visibility'] ?? 'workspace',
                'default_view' => $data['default_view'] ?? ($template !== null && $template !== 'blank' ? 'board' : 'list'),
                'color' => ProjectColor::normalise($data['color'] ?? null),
                'icon' => $data['icon'] ?? null,
                'template' => $template,
                'created_by' => $context->sub,
            ]);
            ProjectMember::query()->create([
                'workspace_id' => $context->workspaceId, 'project_id' => $project->id, 'sub' => $context->sub, 'role' => 'admin',
            ]);

            $written = ['tasks' => [], 'labels' => []];
            if ($payload !== null) {
                $written = $this->write->project($context, $project, $payload, $anchor ?? $this->write->today($context->sub));
            }

            $this->audit->record('project.created', $context->workspaceId, 'project', $project->id, null, [
                'name' => $project->name, 'visibility' => $project->visibility, 'template' => $template,
            ], $context->sub);
            $this->outbox->record(new ProjectChanged('created', (string) $context->workspaceId, $project->id, $context->sub));

            return [$project->refresh(), $written];
        });
    }
}
