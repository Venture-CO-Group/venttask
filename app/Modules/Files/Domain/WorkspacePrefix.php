<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain;

use InvalidArgumentException;

/** Every stored object of a workspace sits under "{workspace ULID}/" (attachments, imports, exports). */
final class WorkspacePrefix
{
    public static function of(string $workspaceId): string
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $workspaceId) !== 1) {
            throw new InvalidArgumentException('A workspace prefix needs a workspace ULID.');
        }

        return $workspaceId.'/';
    }
}
