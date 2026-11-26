<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Listeners;

use App\Modules\Tenancy\Domain\Events\WorkspaceOpened;
use Illuminate\Support\Facades\DB;

/** Spec 5.5: sign-in opens the last used workspace — kept on the (platform-level) profile. */
final class RememberLastWorkspace
{
    public function handle(WorkspaceOpened $event): void
    {
        DB::table('user_profiles')
            ->where('sub', $event->sub)
            ->where(fn ($q) => $q->whereNull('last_workspace_id')->orWhere('last_workspace_id', '!=', $event->workspaceId))
            ->update(['last_workspace_id' => $event->workspaceId, 'updated_at' => now()]);
    }
}
