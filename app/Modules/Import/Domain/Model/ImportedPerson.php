<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/** Someone the source names (assignee, follower): matched to a member later, by e-mail when there is one. */
final readonly class ImportedPerson
{
    public function __construct(
        public string $key,
        public string $name,
        public ?string $email = null,
    ) {}
}
