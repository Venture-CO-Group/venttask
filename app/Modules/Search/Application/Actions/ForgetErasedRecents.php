<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): an erased account's "recently opened" lists go, in every workspace. */
final class ForgetErasedRecents
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('recent_items')->where('sub', $event->sub)->delete();
    }
}
