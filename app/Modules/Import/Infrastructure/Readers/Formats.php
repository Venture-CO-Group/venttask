<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\Contracts\Importer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\Source;

/** The file importers in the order they are tried: the most specific first, the generic CSV last. */
final class Formats
{
    /** @return list<Importer> */
    public static function all(): array
    {
        return [new MondayXlsxImporter, new MondayApiImporter, new AsanaJsonImporter, new AsanaCsvImporter, new GenericCsvImporter];
    }

    public static function for(Source $source): Importer
    {
        foreach (self::all() as $importer) {
            if ($importer->accepts($source)) {
                return $importer;
            }
        }

        throw ImportRefused::unreadable();
    }

    /** Whose export a format is: the `source` of its external_refs, which keeps their ids apart (rule 8). */
    public static function source(string $format): string
    {
        return match (true) {
            str_starts_with($format, 'monday_') => 'monday',
            $format === 'generic_csv' => 'csv',
            default => 'asana',
        };
    }

    public static function named(string $format): Importer
    {
        foreach (self::all() as $importer) {
            if ($importer->format() === $format) {
                return $importer;
            }
        }

        throw ImportRefused::unreadable();
    }
}
