<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Projects\Domain\Models\Section;

/** Sections as plain data for other modules (Tasks places tasks in them). Visibility is the caller's check. */
final class ProjectSections
{
    /** @return list<array{id: string, name: string, position: string, is_done_column: bool, wip_limit: int|null}> */
    public function ofProject(string $projectId): array
    {
        return Section::query()->where('project_id', $projectId)->orderBy('position')->get()
            ->map(fn (Section $s): array => ['id' => $s->id, 'name' => $s->name, 'position' => $s->position, 'is_done_column' => $s->is_done_column, 'wip_limit' => $s->wip_limit])
            ->values()->all();
    }

    /** @return array{id: string, project_id: string, is_done_column: bool}|null */
    public function find(string $sectionId): ?array
    {
        $section = Section::query()->whereKey($sectionId)->first(['id', 'project_id', 'is_done_column']);

        return $section === null ? null : ['id' => $section->id, 'project_id' => $section->project_id, 'is_done_column' => $section->is_done_column];
    }
}
