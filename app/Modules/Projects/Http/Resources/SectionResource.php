<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Resources;

use App\Modules\Projects\Domain\Models\Section;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property Section $resource */
final class SectionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'project_id' => $this->resource->project_id,
            'name' => $this->resource->name,
            'position' => $this->resource->position,
            'is_done_column' => $this->resource->is_done_column,
            'wip_limit' => $this->resource->wip_limit,
        ];
    }
}
