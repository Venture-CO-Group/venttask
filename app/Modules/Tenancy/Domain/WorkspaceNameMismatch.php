<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Illuminate\Validation\ValidationException;

/** M6.12: deleting a workspace asks for its name, typed exactly (rule 4's confirmation dialog). */
final class WorkspaceNameMismatch extends ValidationException implements HasErrorCode
{
    public static function make(): self
    {
        return self::withMessages(['name' => 'errors.workspace_name_mismatch']);
    }

    public function errorCode(): string
    {
        return 'workspace_name_mismatch';
    }
}
