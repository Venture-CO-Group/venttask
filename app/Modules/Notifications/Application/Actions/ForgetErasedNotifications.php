<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): an erased account's notifications, deliveries, settings, mutes and digests go. */
final class ForgetErasedNotifications
{
    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach (['notification_deliveries', 'notifications', 'notification_mutes', 'notification_preferences', 'digest_runs'] as $table) {
            $owner->table($table)->where('sub', $event->sub)->delete();
        }
    }
}
