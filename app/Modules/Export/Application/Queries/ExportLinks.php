<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Queries;

use DateTimeInterface;
use Illuminate\Support\Facades\URL;

/**
 * M6.10 extra 4: the Inbox line's link to a project export — signed (Laravel's URL signature with
 * the app key), expiring with the file (24 h), relative to this app. The signature only proves the
 * link was ours and is still in time; the download itself answers only the requester (404 for
 * anyone else, in any workspace).
 */
final class ExportLinks
{
    public function signed(string $slug, string $exportId, DateTimeInterface $expiresAt): string
    {
        return URL::temporarySignedRoute('exports.file', $expiresAt, ['slug' => $slug, 'export' => $exportId], false);
    }
}
