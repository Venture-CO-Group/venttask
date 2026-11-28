<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * An attachment brought in by an import (spec 11.3): stored like an upload and scanned before
 * anyone can preview it (rule 9). Blocked types and an exhausted quota are refused (null).
 */
interface FileImports
{
    public function store(WorkspaceContext $context, string $taskId, string $name, string $bytes): ?string;
}
