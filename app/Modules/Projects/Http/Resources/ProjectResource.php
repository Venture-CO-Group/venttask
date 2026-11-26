<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Resources;

use App\Modules\Projects\Application\Queries\ProjectView;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\ProjectRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property Project $resource */
final class ProjectResource extends JsonResource
{
    public function __construct(Project $project, private readonly ?ProjectRole $role)
    {
        parent::__construct($project);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ProjectView::of($this->resource, $this->role);
    }

    public function withResponse(Request $request, $response): void
    {
        $response->header('ETag', '"'.$this->resource->version.'"');
    }
}
