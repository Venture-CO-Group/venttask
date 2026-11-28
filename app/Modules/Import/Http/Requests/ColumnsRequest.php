<?php

declare(strict_types=1);

namespace App\Modules\Import\Http\Requests;

use App\Modules\Import\Infrastructure\Readers\GenericCsvImporter;

/** The generic CSV's column choice; validated after the run was found (404 before 422). */
final class ColumnsRequest
{
    /** @return array<string, list<string>> */
    public static function rulesFor(): array
    {
        return [
            'columns' => ['present', 'array:'.implode(',', GenericCsvImporter::ROLES)],
            'columns.*' => ['string', 'max:255'],
            'skip' => ['sometimes', 'array', 'max:200'],
            'skip.*' => ['string', 'max:255'],
        ];
    }
}
