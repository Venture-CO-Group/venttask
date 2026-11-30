<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Models;

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * M6.1 N4: a workspace-level folder above projects (owners and admins manage it).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property int $position
 * @property string $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ProjectFolder extends Model
{
    use BelongsToWorkspace;

    protected $table = 'project_folders';

    protected $guarded = [];

    protected $casts = ['position' => 'integer'];
}
