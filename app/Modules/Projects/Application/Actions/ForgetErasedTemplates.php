<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * M6.13 (H19): an erased account's personal templates go (only they could see or use them). A
 * workspace or project template stays with the workspace; its author reads "Deleted user".
 */
final class ForgetErasedTemplates
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('project_templates')->where('owner_sub', $event->sub)->where('scope', 'personal')->delete();
    }
}
