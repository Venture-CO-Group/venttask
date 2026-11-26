<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Illuminate\Validation\ValidationException;

/** Spec 5.5: at most 3 free workspaces created per account (joining others is unlimited). */
final class WorkspaceLimitReached extends ValidationException implements HasErrorCode
{
    public const FREE_WORKSPACES_PER_ACCOUNT = 3;

    public static function make(): self
    {
        // The value is the translation key; the UI renders errors.workspace_limit_reached in the user's language.
        return self::withMessages(['name' => 'errors.workspace_limit_reached']);
    }

    public function errorCode(): string
    {
        return 'workspace_limit_reached';
    }
}
