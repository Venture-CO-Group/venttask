<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): an erased account's My Day plan goes (the tasks themselves stay). */
final class ForgetErasedMyDay
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('my_day_entries')->where('sub', $event->sub)->delete();
    }
}
