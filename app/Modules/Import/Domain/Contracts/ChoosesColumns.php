<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Contracts;

use App\Modules\Import\Domain\Model\Source;

/**
 * An importer whose source does not say which column is what: it guesses, and the wizard lets one
 * choose (role → column). The role `done` is not a column but a label of the chosen `status` column.
 */
interface ChoosesColumns extends Importer
{
    /** @return list<string> */
    public static function roles(): array;

    /** @return array<string, string> the first guess: role → column */
    public function guessColumns(Source $source): array;
}
