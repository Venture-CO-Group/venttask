<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): an erased account's API token goes, and the import hand-overs waiting for its address. */
final class ForgetErasedHandOvers
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('import_runs')->where('token_sub', $event->sub)->update(['token_sealed' => null, 'token_sub' => null]);
        if ($event->email === null || $event->email === '') {
            return;
        }
        DB::connection('pgsql_owner')->table('import_pending_assignees')->where('email', mb_strtolower($event->email))->delete();
    }
}
