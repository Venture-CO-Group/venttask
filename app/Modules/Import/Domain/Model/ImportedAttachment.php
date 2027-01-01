<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/**
 * An attachment (spec 11.3: only through the API). Asana-hosted ones are downloaded and stored
 * (then scanned); one that lives elsewhere (Drive, Dropbox, …) is kept as a link.
 */
final readonly class ImportedAttachment
{
    public function __construct(
        public string $externalId,
        public string $name,
        public string $host,             // asana | monday | gdrive | dropbox | box | onedrive | external …
        public ?string $viewUrl = null,  // where a person opens it (kept as a link for external hosts)
    ) {}

    /** In the service's own store: the import can download it. */
    public function isHosted(): bool
    {
        return in_array($this->host, ['asana', 'monday'], true);
    }
}
