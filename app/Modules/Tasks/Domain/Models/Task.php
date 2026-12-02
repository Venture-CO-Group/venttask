<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Models;

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string|null $parent_id
 * @property string $root_id
 * @property string|null $recurrence
 * @property string $title
 * @property string|null $assignee_sub
 * @property string $priority
 * @property Carbon|null $start_on
 * @property Carbon|null $due_on
 * @property Carbon|null $due_at
 * @property string $position
 * @property Carbon|null $completed_at
 * @property string|null $completed_by
 * @property string $created_by
 * @property int $version
 * @property int $description_version M7.10: the description's own version (shared-editing checkpoints move only this)
 * @property array<string, mixed>|null $description allowlisted Tiptap JSON (RichText)
 * @property string|null $description_text
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by
 * @property string|null $deleted_batch
 * @property string $type task | milestone | approval (TaskType)
 * @property string|null $approval_status pending | approved | changes_requested | rejected (approval only)
 * @property string|null $follow_up_of
 * @property string|null $cover_file_id
 * @property int|null $estimate_minutes M6.4 T5, whole minutes
 * @property string|null $approval_decided_by M6.10: who decided the approval (null while waiting)
 * @property Carbon|null $approval_decided_at
 * @property string|null $approval_comment the optional reason given with the decision
 */
final class Task extends Model
{
    use BelongsToWorkspace;
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'start_on' => 'date:Y-m-d',
        'due_on' => 'date:Y-m-d',
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
        'approval_decided_at' => 'datetime',
        'version' => 'integer',
        'description_version' => 'integer',
        'estimate_minutes' => 'integer',
        'description' => 'array',
    ];
}
