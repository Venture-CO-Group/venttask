<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/**
 * A custom field of the source with the type it maps to (spec 11.3: enum → select, multi-enum →
 * multi_select, number, text, date, people → person; a checkbox-like yes/no stays a select).
 * `inferred` is true when the type was guessed from the values (a CSV has no types).
 */
final readonly class ImportedField
{
    /** @param  list<string>  $options  for select and multi_select, in first-seen order */
    public function __construct(
        public string $key,
        public string $name,
        public string $type,
        public array $options = [],
        public bool $inferred = false,
    ) {}
}
