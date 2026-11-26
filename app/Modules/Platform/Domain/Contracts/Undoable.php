<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/** The reverse of a destructive Action (ADR-0005). Runs inside the original workspace's scope. */
interface Undoable
{
    /** @param array<string, mixed> $payload what the Action stored when it issued the token */
    public function undo(array $payload): void;
}
