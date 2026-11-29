<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): import hand-overs waiting for an erased account's address go. */
final class ForgetErasedHandOvers
{
    public function handle(AccountErased $event): void
    {
        if ($event->email === null || $event->email === '') {
            return;
        }
        DB::connection('pgsql_owner')->table('import_pending_assignees')->where('email', mb_strtolower($event->email))->delete();
    }
}
