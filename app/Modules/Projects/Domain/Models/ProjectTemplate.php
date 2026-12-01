<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Models;

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * M6.5 T6: a saved project or task template (TemplatePayload), for the workspace or for one person.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $kind project | task
 * @property string $scope workspace | personal | project (M6.10: one project's)
 * @property string|null $project_id the project of a 'project' template
 * @property int $use_count how often it was applied (M6.10: "used N×")
 * @property string $owner_sub
 * @property string $name
 * @property string|null $description
 * @property string|null $color
 * @property int $version
 * @property array<string, mixed> $payload
 * @property int $section_count
 * @property int $task_count
 * @property int $subtask_count
 * @property array{sections: list<string>, tasks: list<string>} $preview
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ProjectTemplate extends Model
{
    use BelongsToWorkspace;

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'preview' => 'array',
        'version' => 'integer',
        'section_count' => 'integer',
        'task_count' => 'integer',
        'subtask_count' => 'integer',
        'use_count' => 'integer',
        'deleted_at' => 'datetime',
    ];
}
