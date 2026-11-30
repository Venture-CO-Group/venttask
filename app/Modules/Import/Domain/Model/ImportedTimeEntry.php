<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/** M6.4 T5: one entry of Asana's time tracking — who (a person key), how many minutes, on which day (Y-m-d). */
final readonly class ImportedTimeEntry
{
    public function __construct(
        public string $externalId,
        public ?string $personKey,
        public int $minutes,
        public string $enteredOn,
    ) {}
}
