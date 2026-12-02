<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * M6.12: rolling the workspace-deletion migrations back would silently bring every deleted (and every
 * erased) workspace back to life — its pages, public forms, timers. Every down() of them asks this
 * first, before it changes anything, so a rollback can never half-run. Runs on the migration's
 * connection (the owner role, which sees every workspace).
 */
final class DeletionRollbackGuard
{
    public static function refuseWhileDeletedWorkspacesExist(): void
    {
        if (DB::table('workspaces')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Deleted workspaces exist: rolling back M6.12 would resurrect them. Restore or erase them first.');
        }
    }
}
