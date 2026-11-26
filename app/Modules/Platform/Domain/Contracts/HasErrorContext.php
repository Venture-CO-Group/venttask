<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/** An error that answers with more than { message, errors, code } — e.g. a 409 with the current state. */
interface HasErrorContext
{
    /** @return array<string, mixed> merged into the error body (never overrides message / errors / code) */
    public function errorContext(): array;
}
