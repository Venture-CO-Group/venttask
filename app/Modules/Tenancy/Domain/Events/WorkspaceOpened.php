<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

final readonly class WorkspaceOpened
{
    public function __construct(public string $sub, public string $workspaceId) {}
}
