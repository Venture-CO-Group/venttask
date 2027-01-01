<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/** One uploaded file: its name (only its extension is looked at) and its bytes. */
final readonly class Source
{
    public function __construct(
        public string $name,
        public string $bytes,
        /** Our own snapshot of an API, not a file someone uploaded: only then are its file ids asked with a token. */
        public bool $viaApi = false,
    ) {}

    public function extension(): string
    {
        return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }
}
