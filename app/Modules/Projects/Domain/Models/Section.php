<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Models;

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $project_id
 * @property string $name
 * @property string $position
 * @property bool $is_done_column
 * @property int|null $wip_limit
 */
final class Section extends Model
{
    use BelongsToWorkspace;

    protected $guarded = [];

    protected $casts = ['is_done_column' => 'boolean', 'wip_limit' => 'integer'];
}
