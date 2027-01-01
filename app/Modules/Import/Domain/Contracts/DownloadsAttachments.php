<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Contracts;

use App\Modules\Import\Domain\SecretToken;

/** A service whose files an import brings along. The links it gives live briefly: ask right before the download. */
interface DownloadsAttachments
{
    /** How many links to ask for at once: one where they expire in minutes, more where calls are counted. */
    public function linksPerCall(): int;

    /**
     * @param  list<string>  $ids
     * @return array<string, string|null> id → download URL, null when there is none
     */
    public function downloadUrls(SecretToken $token, array $ids): array;

    /** The bytes behind such a URL — null if the host is not the service's or it is too large. */
    public function download(SecretToken $token, string $url, int $maxBytes): ?string;
}
