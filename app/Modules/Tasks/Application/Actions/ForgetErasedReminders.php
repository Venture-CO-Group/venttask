<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * spec 18 (H33), M6.2 T8: an erased account's own reminders go (personal data); M6.3 N8: so does their
 * capacity; M6.4 T5: their running timer goes and their entries' notes are emptied — the minutes stay
 * (the project's totals), shown as "Deleted user" like their comments.
 */
final class ForgetErasedReminders
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('task_reminders')->where('sub', $event->sub)->delete();
        DB::connection('pgsql_owner')->table('member_capacity')->where('sub', $event->sub)->delete();
        DB::connection('pgsql_owner')->table('time_entries')->where('sub', $event->sub)->where('source', 'timer')->whereNull('ended_at')->delete();
        DB::connection('pgsql_owner')->table('time_entries')->where('sub', $event->sub)->whereNotNull('note')->update(['note' => null]);
    }
}
