<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Models;

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A task's place in one project: its section and position there (ADR-0004).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $project_id
 * @property string $task_id
 * @property string|null $section_id
 * @property string $position
 */
final class ProjectTask extends Model
{
    use BelongsToWorkspace;

    protected $table = 'project_tasks';

    protected $guarded = [];
}
