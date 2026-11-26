<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\IssuedUndo;

interface UndoTokens
{
    /**
     * Issues a single-use token for the current user in the current workspace (60 s server-side).
     *
     * @param  class-string<Undoable>  $undoable
     * @param  array<string, mixed>  $payload
     */
    public function issue(string $undoable, array $payload): IssuedUndo;
}
