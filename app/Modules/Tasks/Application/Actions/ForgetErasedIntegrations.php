<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33), M6.8: an erased account's calendar feeds and e-mail addresses go — every URL and address stops at once. */
final class ForgetErasedIntegrations
{
    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach (['calendar_feeds', 'inbound_addresses'] as $table) {
            $owner->table($table)->where('sub', $event->sub)->delete();
        }
    }
}
