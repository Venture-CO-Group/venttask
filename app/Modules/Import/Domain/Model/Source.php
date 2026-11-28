<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/** One uploaded file: its name (only its extension is looked at) and its bytes. */
final readonly class Source
{
    public function __construct(
        public string $name,
        public string $bytes,
    ) {}

    public function extension(): string
    {
        return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }
}
