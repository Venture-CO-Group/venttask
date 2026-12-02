<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * An outbox event that may say what caused it (ADR-0021, ADR-0022): `import` — written by an import run
 * (rule 8: an import sends nothing, so subscribers never see it); later `automation:{rule}`. Null: a
 * person's own action.
 */
interface CausedEvent
{
    public const IMPORT = 'import';

    public function cause(): ?string;
}
