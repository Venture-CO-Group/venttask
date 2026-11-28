<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Projects\Domain\Contracts\SectionContents;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Str;

/** The Tasks side of the Projects contracts: template sample tasks and "is this section empty". */
final class TemplateTasks implements SectionContents, TemplateTaskWriter
{
    public function write(WorkspaceContext $context, string $projectId, array $titlesBySection): void
    {
        $projectPosition = null;
        foreach ($titlesBySection as $sectionId => $titles) {
            $sectionPosition = null;
            foreach ($titles as $title) {
                $id = (string) Str::ulid();
                $projectPosition = FractionalIndex::between($projectPosition, null);
                $sectionPosition = FractionalIndex::between($sectionPosition, null);
                Task::query()->create([
                    'id' => $id, 'workspace_id' => $context->workspaceId, 'root_id' => $id,
                    'title' => $title, 'position' => $projectPosition, 'created_by' => $context->sub,
                ]);
                ProjectTask::query()->create([
                    'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'task_id' => $id,
                    'section_id' => $sectionId === '' ? null : $sectionId, 'position' => $sectionPosition, // '' = no section (a blank project)
                ]);
            }
        }
    }

    public function hasTasks(string $sectionId): bool
    {
        // Trashed tasks count: restoring one must find its section again.
        return ProjectTask::query()->where('section_id', $sectionId)->exists();
    }
}
