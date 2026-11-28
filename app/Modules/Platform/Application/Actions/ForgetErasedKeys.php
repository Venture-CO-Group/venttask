<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): an erased account's stored responses (idempotency) and undo snapshots go. */
final class ForgetErasedKeys
{
    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->table('idempotency_keys')->where('sub', $event->sub)->delete();
        $owner->table('undo_tokens')->where('sub', $event->sub)->delete();
    }
}
