<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

use RuntimeException;

final class MissingWorkspaceContext extends RuntimeException
{
    public static function forJob(object $job): self
    {
        return new self(sprintf('Job %s carries no WorkspaceContext and was not run.', $job::class));
    }
}
