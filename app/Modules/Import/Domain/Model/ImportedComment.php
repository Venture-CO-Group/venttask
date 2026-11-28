<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/** A story of type comment (spec 11.3: only through the API), with its original author and time. */
final readonly class ImportedComment
{
    public function __construct(
        public string $externalId,
        public ?string $authorKey,
        public string $authorName,
        public string $text,
        public ?string $createdAt,
    ) {}
}
