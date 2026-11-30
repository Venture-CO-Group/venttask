<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/** M6.2 T1 "Duplicate": a task's labels and custom-field values onto its copy (inside the copy's transaction). */
interface TaskCopies
{
    /**
     * @param  list<string>  $projectIds  the copy's projects: a custom field of another project is not copied
     */
    public function copy(WorkspaceContext $context, string $fromTaskId, string $toTaskId, array $projectIds): void;
}
