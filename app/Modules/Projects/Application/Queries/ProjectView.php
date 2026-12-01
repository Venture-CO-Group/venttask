<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\ProjectRole;

/** The /v1 shape of a project (ProjectResource and the 409 `current` body share it). */
final class ProjectView
{
    /** @return array<string, mixed> */
    public static function of(Project $project, ?ProjectRole $role): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'description' => $project->description,
            'color' => $project->color,
            'icon' => $project->icon,
            // M6.1 N4: the workspace folder it sits in (an addition to /v1).
            'folder_id' => is_string($folder = $project->getAttribute('folder_id')) ? trim($folder) : null,
            'visibility' => $project->visibility,
            // Closing review (security #3, an addition to /v1): a copy of a private project stays private.
            'stays_private' => (bool) ($project->duplicated_from_private ?? false),
            'default_view' => $project->default_view,
            'member_default_role' => $project->member_default_role,
            'template' => $project->template,
            'archived' => $project->archived_at !== null,
            // M6.3 N6, N2 (additions to /v1): the latest status, the weekly reminder, the card default.
            'status' => $project->status,
            'status_reminders' => $project->status_reminders ?? true,
            'card_defaults' => $project->card_defaults === null ? null : (object) $project->card_defaults,
            'role' => $role?->value,
            'version' => $project->version,
            'created_at' => $project->created_at?->toIso8601ZuluString(),
            'updated_at' => $project->updated_at?->toIso8601ZuluString(),
        ];
    }
}
