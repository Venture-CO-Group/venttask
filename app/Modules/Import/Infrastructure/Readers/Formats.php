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
        return [new AsanaJsonImporter, new AsanaCsvImporter, new GenericCsvImporter];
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
