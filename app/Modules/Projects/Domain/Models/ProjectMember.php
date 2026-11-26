<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Models;

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $project_id
 * @property string $sub
 * @property string $role
 */
final class ProjectMember extends Model
{
    use BelongsToWorkspace;

    protected $guarded = [];
}
