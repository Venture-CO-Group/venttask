<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/** Step 2 of the wizard (spec 11.2): what the file is. */
final readonly class Detection
{
    /** @param  list<string>  $columns */
    public function __construct(
        public string $format,          // asana_csv | asana_json | generic_csv
        public string $encoding,        // utf-8 | utf-8-bom | windows-1250
        public ?string $delimiter,      // for CSV
        public int $rows,
        public array $columns,
    ) {}
}
