<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Models;

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $description
 * @property string|null $color
 * @property string|null $icon
 * @property string|null $folder_id
 * @property string $visibility
 * @property bool $duplicated_from_private
 * @property string $default_view
 * @property string $member_default_role
 * @property string|null $template
 * @property string $created_by
 * @property int $version
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by
 * @property string|null $status
 * @property bool $status_reminders
 * @property array<string, mixed>|null $card_defaults
 */
final class Project extends Model
{
    use BelongsToWorkspace;
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'archived_at' => 'datetime',
        'version' => 'integer',
        'status_reminders' => 'boolean',
        'card_defaults' => 'array',
    ];

    /** @return HasMany<Section, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class)->orderBy('position');
    }
}
